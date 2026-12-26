<?php

namespace App\Payments\PayPal;

use App\Enums\PaymentGateway;
use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Payments\Contracts\RefundsToOriginalMethod;
use App\Payments\OriginalMethodRefunds;
use App\Support\Brand;
use Illuminate\Support\Str;
use LogicException;

/**
 * Money back to the payer's PayPal account (P32). Staff start it from the payment page; a refund made in PayPal's own
 * dashboard arrives by webhook and is recorded the same way. Each PayPal refund ID is recorded once.
 */
class PayPalRefunds implements RefundsToOriginalMethod
{
    public function __construct(
        private readonly PayPalApi $api,
        private readonly OriginalMethodRefunds $refunds,
    ) {}

    public function refundableCents(Payment $payment): int
    {
        return $this->refunds->refundableCents($payment);
    }

    public function refund(Payment $payment, int $cents, string $reason, User $staff): Refund
    {
        $captureId = $payment->gateway_reference;

        if ($payment->gateway !== PaymentGateway::PayPal || ! is_string($captureId) || $captureId === '') {
            throw new LogicException('Only a PayPal capture can be refunded through PayPal.');
        }

        return $this->refunds->oneAtATime($payment, function () use ($payment, $captureId, $cents, $reason, $staff): Refund {
            $this->refunds->guard($payment, $cents);

            $response = $this->api->refundCapture($captureId, [
                'amount' => ['currency_code' => 'EUR', 'value' => PayPalAmount::value($cents)],
                'note_to_payer' => Str::limit(Brand::name().' refund: '.$reason, 250),
            ], 'nn-refund-'.$payment->uuid.'-'.$payment->refunds()->count().'-'.$cents);

            $refundId = $response['id'] ?? null;

            if (! is_string($refundId)) {
                throw new PayPalError('PayPal answered the refund without a refund ID.');
            }

            return $this->record($payment, $refundId, $cents, is_string($response['status'] ?? null) ? $response['status'] : '', $reason, $staff);
        });
    }

    /**
     * Records a PayPal refund of a payment, once per refund ID; a later call updates its status.
     */
    public function record(Payment $payment, string $refundId, int $cents, string $paypalStatus, string $reason, ?User $staff = null): Refund
    {
        $status = match ($paypalStatus) {
            'COMPLETED' => RefundStatus::Completed,
            'PENDING' => RefundStatus::Pending,
            default => RefundStatus::Failed,
        };

        return $this->refunds->record($payment, $refundId, $cents, $status, $reason, $staff);
    }
}
