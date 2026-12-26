<?php

namespace App\Checkout;

use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Payments\Gateways;

/**
 * Payment methods a customer can choose: those with an adapter (bank transfer and account credit P31, PayPal P32,
 * BTCPay P33) whose settings are complete in Admin → Settings → Payments. Account credit only when it covers the
 * amount. WebMoney was dropped on 2026-09-23.
 */
class PaymentMethods
{
    /**
     * The order methods are offered in. The law sets it for consumers: first those that can't involve credit, then those
     * that can (PayPal has its own), and none may be chosen in advance (Consumer Protection Act 6:12 b §).
     */
    private const ORDER = [
        PaymentGateway::AccountCredit,
        PaymentGateway::BankTransfer,
        PaymentGateway::Btcpay,
        PaymentGateway::PayPal,
        // Only a demo has this one, and there it stands alone beside the credit (P76).
        PaymentGateway::Demo,
    ];

    public function __construct(private readonly Gateways $gateways) {}

    /**
     * @return array<string, string> Gateway value => label, in the order they are offered
     */
    public function available(?Account $account = null, int $amountCents = 0): array
    {
        $methods = [];

        foreach (self::ORDER as $gateway) {
            if ($this->gateways->has($gateway) && $this->gateways->for($gateway)->isAvailable($account, $amountCents)) {
                $methods[$gateway->value] = self::label($gateway);
            }
        }

        return $methods;
    }

    /**
     * Methods that can add account credit.
     *
     * @return array<string, string>
     */
    public function forTopUp(): array
    {
        return array_filter(
            $this->available(),
            fn (string $value): bool => $this->gateways->for(PaymentGateway::from($value))->canTopUp(),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public static function label(PaymentGateway $gateway): string
    {
        return match ($gateway) {
            PaymentGateway::BankTransfer => __('Bank transfer'),
            PaymentGateway::PayPal => __('PayPal'),
            PaymentGateway::Btcpay => __('Bitcoin (BTCPay)'),
            PaymentGateway::AccountCredit => __('Account credit'),
            PaymentGateway::Demo => __('Test payment'),
        };
    }

    /**
     * How long the customer has to pay with this method.
     */
    public function paymentHours(PaymentGateway $gateway): int
    {
        return $this->gateways->has($gateway)
            ? $this->gateways->for($gateway)->paymentHours()
            : config()->integer('northname.checkout.payment_hours');
    }
}
