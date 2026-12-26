<?php

namespace App\Payments\BtcPay;

use App\Enums\PaymentGateway;
use App\Models\GatewayEvent;
use App\Models\User;
use App\Settings\Groups\PaymentSettings;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * BTCPay webhook deliveries (P33). The BTCPay-Sig header must be the HMAC-SHA256 of the raw body with the webhook
 * secret; deliveries from another store are ignored, and each delivery ID is handled once (gateway_events).
 *
 * The payload itself is only a nudge: every invoice event makes BtcPayCheckout::sync() read the invoice from the API,
 * so a forged or stale amount could never be recorded. An invalid invoice alerts staff.
 */
class BtcPayWebhooks
{
    public function __construct(
        private readonly PaymentSettings $settings,
        private readonly BtcPayCheckout $checkout,
    ) {}

    /**
     * @return int HTTP status for BTCPay: 200 handled or ignored, 400 not genuine, 503 try again later
     */
    public function handle(?string $signature, string $rawBody): int
    {
        $secret = $this->settings->value('btcpay_webhook_secret');

        if (! is_string($secret) || $secret === '') {
            return 503;
        }

        if (! is_string($signature) || ! hash_equals('sha256='.hash_hmac('sha256', $rawBody, $secret), strtolower($signature))) {
            return 400;
        }

        $event = json_decode($rawBody, true);

        if (! is_array($event) || ! is_string($event['deliveryId'] ?? null) || ! is_string($event['type'] ?? null)) {
            return 400;
        }

        if (($event['storeId'] ?? null) !== $this->settings->value('btcpay_store_id')) {
            return 200;
        }

        $invoiceId = is_string($event['invoiceId'] ?? null) ? $event['invoiceId'] : null;

        try {
            $record = GatewayEvent::create([
                'gateway' => PaymentGateway::Btcpay,
                'event_id' => Str::limit($event['deliveryId'], 120, ''),
                'type' => Str::limit($event['type'], 60, ''),
                'resource_id' => $invoiceId === null ? null : Str::limit($invoiceId, 120, ''),
                'outcome' => 'received',
            ]);
        } catch (UniqueConstraintViolationException) {
            $previous = GatewayEvent::query()->where('gateway', PaymentGateway::Btcpay->value)->where('event_id', $event['deliveryId'])->first();

            if ($previous === null || $previous->outcome !== 'failed') {
                return 200;
            }

            $record = $previous;
        }

        if ($invoiceId === null || ! str_starts_with($event['type'], 'Invoice')) {
            $record->update(['outcome' => 'ignored', 'note' => 'Not an invoice event']);

            return 200;
        }

        try {
            $state = $this->checkout->sync($invoiceId);
        } catch (Throwable $exception) {
            report($exception);
            $record->update(['outcome' => 'failed', 'note' => Str::limit($exception->getMessage(), 250)]);

            return 503;
        }

        if ($state->request === null) {
            $record->update(['outcome' => 'ignored', 'note' => 'Invoice not created by Northname']);

            return 200;
        }

        if ($event['type'] === 'InvoiceInvalid') {
            $this->alert($invoiceId, $state);
        }

        $record->update([
            'outcome' => 'processed',
            'note' => Str::limit(sprintf('%s/%s, %s', $state->status, $state->additionalStatus, $state->settlement === null ? 'nothing new' : 'payment '.$state->settlement->outcome), 250),
        ]);

        return 200;
    }

    private function alert(string $invoiceId, BtcPayInvoiceState $state): void
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty()) {
            return;
        }

        Notification::make()
            ->warning()
            ->title('A BTCPay invoice was marked invalid')
            ->body(sprintf('Invoice %s (%s) is invalid: a payment was double-spent, or someone marked it invalid in BTCPay. Check the invoice there and the payment request in Billing → Payment requests.', $invoiceId, $state->additionalStatus))
            ->sendToDatabase($staff);
    }
}
