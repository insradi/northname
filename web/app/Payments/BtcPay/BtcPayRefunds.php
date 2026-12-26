<?php

namespace App\Payments\BtcPay;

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
 * Bitcoin refunds through BTCPay pull payments (P33). Northname can't send coins to an address it doesn't know, so
 * BTCPay creates a pull payment for the euro amount; the customer opens its link, enters their own address and claims
 * it, and the store owner approves the payout in BTCPay. The refund stays "pending" here until then.
 */
class BtcPayRefunds implements RefundsToOriginalMethod
{
    public function __construct(
        private readonly BtcPayApi $api,
        private readonly OriginalMethodRefunds $refunds,
    ) {}

    public function refundableCents(Payment $payment): int
    {
        return $this->refunds->refundableCents($payment);
    }

    public function refund(Payment $payment, int $cents, string $reason, User $staff): Refund
    {
        $invoiceId = Str::before((string) $payment->gateway_reference, ':');

        if ($payment->gateway !== PaymentGateway::Btcpay || $invoiceId === '') {
            throw new LogicException('Only a BTCPay invoice payment can be refunded through BTCPay.');
        }

        return $this->refunds->oneAtATime($payment, function () use ($payment, $invoiceId, $cents, $reason, $staff): Refund {
            $this->refunds->guard($payment, $cents);

            $pullPayment = $this->api->refundInvoice($invoiceId, [
                'name' => Brand::name().' refund',
                'description' => Str::limit($reason, 200),
                'paymentMethod' => $this->paymentMethod($invoiceId),
                'refundVariant' => 'Custom',
                'customAmount' => sprintf('%d.%02d', intdiv($cents, 100), $cents % 100),
                'customCurrency' => 'EUR',
            ]);

            $pullPaymentId = $pullPayment['id'] ?? null;
            $link = $pullPayment['viewLink'] ?? null;

            if (! is_string($pullPaymentId) || ! is_string($link)) {
                throw new BtcPayError('BTCPay created no pull payment for the refund.');
            }

            return $this->refunds->record($payment, $pullPaymentId, $cents, RefundStatus::Pending, $reason, $staff, $link);
        });
    }

    /**
     * The payment method the customer paid with (on-chain or Lightning), which the refund is paid out in.
     */
    private function paymentMethod(string $invoiceId): string
    {
        foreach ($this->api->paymentMethods($invoiceId) as $method) {
            $id = is_array($method) ? ($method['paymentMethodId'] ?? $method['paymentMethod'] ?? null) : null;

            if (is_string($id) && is_array($method['payments'] ?? null) && $method['payments'] !== []) {
                return $id;
            }
        }

        throw new LogicException('BTCPay shows no payment on this invoice to refund.');
    }
}
