<?php

namespace App\Payments\PayPal;

use App\Billing\AccountFreeze;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\GatewayEvent;
use App\Models\Payment;
use App\Models\User;
use App\Settings\Groups\PaymentSettings;
use App\Support\Audit;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * PayPal webhook deliveries (P32). Every delivery is checked with PayPal before anything happens, and each event ID is
 * handled once (gateway_events). Handled events:
 *
 * - PAYMENT.CAPTURE.COMPLETED: records the payment, like the return page (a pending capture that completes later)
 * - PAYMENT.CAPTURE.REFUNDED: records a refund, including one made in PayPal's dashboard
 * - PAYMENT.CAPTURE.REVERSED: a chargeback; the payment is marked reversed and the account frozen
 * - PAYMENT.CAPTURE.DENIED and CUSTOMER.DISPUTE.CREATED: staff are alerted
 */
class PayPalWebhooks
{
    public const EVENTS = [
        'PAYMENT.CAPTURE.COMPLETED',
        'PAYMENT.CAPTURE.REFUNDED',
        'PAYMENT.CAPTURE.REVERSED',
        'PAYMENT.CAPTURE.DENIED',
        'CUSTOMER.DISPUTE.CREATED',
    ];

    public function __construct(
        private readonly PayPalApi $api,
        private readonly PaymentSettings $settings,
        private readonly PayPalCheckout $checkout,
        private readonly PayPalRefunds $refunds,
        private readonly AccountFreeze $freeze,
    ) {}

    /**
     * @param  array<string, string|null>  $headers  Lower-case header names
     * @return int HTTP status for PayPal: 200 handled or ignored, 400 not genuine, 503 try again later
     */
    public function handle(array $headers, string $rawBody): int
    {
        $webhookId = $this->settings->value('paypal_webhook_id');

        if (! is_string($webhookId) || $webhookId === '') {
            // Not set up yet: PayPal retries for days, so nothing is lost once the ID is entered.
            return 503;
        }

        try {
            if (! $this->api->verifyWebhook($headers, $rawBody, $webhookId)) {
                return 400;
            }
        } catch (PayPalError $error) {
            report($error);

            return 503;
        }

        $event = json_decode($rawBody, true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['event_type'] ?? null)) {
            return 400;
        }

        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];

        try {
            $record = GatewayEvent::create([
                'gateway' => PaymentGateway::PayPal,
                'event_id' => $event['id'],
                'type' => Str::limit($event['event_type'], 60, ''),
                'resource_id' => is_string($resource['id'] ?? null) ? Str::limit($resource['id'], 120, '') : null,
                'outcome' => 'received',
            ]);
        } catch (UniqueConstraintViolationException) {
            $previous = GatewayEvent::query()->where('gateway', PaymentGateway::PayPal->value)->where('event_id', $event['id'])->first();

            // Handled before. A delivery that failed half-way is tried again.
            if ($previous === null || $previous->outcome !== 'failed') {
                return 200;
            }

            $record = $previous;
        }

        try {
            [$outcome, $note] = $this->process($event['event_type'], $resource);
        } catch (Throwable $exception) {
            report($exception);
            $record->update(['outcome' => 'failed', 'note' => Str::limit($exception->getMessage(), 250)]);

            return 503;
        }

        $record->update(['outcome' => $outcome, 'note' => $note === null ? null : Str::limit($note, 250)]);

        return 200;
    }

    /**
     * @param  array<array-key, mixed>  $resource
     * @return array{0: string, 1: string|null}
     */
    private function process(string $type, array $resource): array
    {
        return match ($type) {
            'PAYMENT.CAPTURE.COMPLETED' => $this->captureCompleted($resource),
            'PAYMENT.CAPTURE.REFUNDED' => $this->captureRefunded($resource),
            'PAYMENT.CAPTURE.REVERSED' => $this->captureReversed($resource),
            'PAYMENT.CAPTURE.DENIED' => $this->alert('A PayPal payment was denied', 'Capture '.$this->string($resource['id'] ?? null).' was denied by PayPal. Nothing was recorded; the order keeps waiting for payment.'),
            'CUSTOMER.DISPUTE.CREATED' => $this->alert('A PayPal dispute was opened', 'Dispute '.$this->string($resource['dispute_id'] ?? null).' ('.$this->string($resource['reason'] ?? null).'). Answer it in PayPal\'s Resolution Center. The account is frozen only if the money is taken back.'),
            default => ['ignored', 'Event type not handled'],
        };
    }

    /**
     * @param  array<array-key, mixed>  $capture
     * @return array{0: string, 1: string|null}
     */
    private function captureCompleted(array $capture): array
    {
        $settlement = $this->checkout->recordCapture($capture);

        return $settlement === null ? ['ignored', 'Capture not completed or not in euros'] : ['processed', 'Payment '.$settlement->outcome];
    }

    /**
     * @param  array<array-key, mixed>  $refund
     * @return array{0: string, 1: string|null}
     */
    private function captureRefunded(array $refund): array
    {
        $payment = $this->paymentForRefund($refund);
        $refundId = $refund['id'] ?? null;
        $cents = PayPalAmount::euroCents($refund['amount'] ?? null);

        if ($payment === null || ! is_string($refundId) || $cents === null) {
            return ['ignored', 'Refund of a payment we do not know'];
        }

        $this->refunds->record($payment, $refundId, $cents, $this->string($refund['status'] ?? null), 'Refunded in PayPal');

        return ['processed', 'Refund recorded'];
    }

    /**
     * @param  array<array-key, mixed>  $reversal
     * @return array{0: string, 1: string|null}
     */
    private function captureReversed(array $reversal): array
    {
        $payment = $this->paymentForRefund($reversal);

        if ($payment === null) {
            return $this->alert('A PayPal payment was taken back', 'PayPal reversed a payment Northname has no record of (reversal '.$this->string($reversal['id'] ?? null).').');
        }

        $payment->update(['status' => PaymentStatus::Reversed]);
        Audit::record('payment.reversed', null, ['payment' => $payment->uuid, 'gateway' => PaymentGateway::PayPal->value], $payment->account_id);

        $account = $payment->account()->firstOrFail();
        $this->freeze->freeze($account, sprintf('PayPal chargeback of payment %s (%s)', $payment->gateway_reference, $this->string($reversal['status_details']['reason'] ?? 'no reason given')));

        return ['processed', 'Payment reversed, account frozen'];
    }

    /**
     * Refund and reversal resources point at their capture with an "up" link.
     *
     * @param  array<array-key, mixed>  $resource
     */
    private function paymentForRefund(array $resource): ?Payment
    {
        $captureId = null;

        foreach (is_array($resource['links'] ?? null) ? $resource['links'] : [] as $link) {
            if (is_array($link) && ($link['rel'] ?? null) === 'up' && is_string($link['href'] ?? null)
                && preg_match('#/captures/([A-Za-z0-9-]+)$#', $link['href'], $match) === 1) {
                $captureId = $match[1];
            }
        }

        return $captureId === null ? null : Payment::query()
            ->where('gateway', PaymentGateway::PayPal->value)
            ->where('gateway_reference', $captureId)
            ->first();
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function alert(string $title, string $body): array
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()->warning()->title($title)->body($body)->sendToDatabase($staff);
        }

        return ['processed', 'Staff alerted'];
    }

    private function string(mixed $value): string
    {
        return is_scalar($value) ? Str::limit((string) $value, 80) : '?';
    }
}
