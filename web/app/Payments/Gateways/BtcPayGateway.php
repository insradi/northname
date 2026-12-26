<?php

namespace App\Payments\Gateways;

use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\PaymentRequest;
use App\Payments\Contracts\Gateway;
use App\Payments\PaymentInstructions;
use App\Settings\Groups\PaymentSettings;

/**
 * Bitcoin through BTCPay Server (P33). The invoice is created when the customer clicks through
 * (BtcPayController::start): its exchange rate only holds for BTCPay's invoice lifetime.
 */
class BtcPayGateway implements Gateway
{
    public function __construct(private readonly PaymentSettings $settings) {}

    public function key(): PaymentGateway
    {
        return PaymentGateway::Btcpay;
    }

    public function isAvailable(?Account $account = null, int $amountCents = 0): bool
    {
        return $this->settings->missingRequired(PaymentSettings::BTCPAY) === [];
    }

    public function canTopUp(): bool
    {
        return true;
    }

    public function paymentHours(): int
    {
        return config()->integer('northname.checkout.payment_hours');
    }

    public function prepare(PaymentRequest $request): void {}

    public function instructions(PaymentRequest $request): PaymentInstructions
    {
        return new PaymentInstructions(
            __('Pay with bitcoin. The amount in bitcoin is fixed for a short time on the payment page, and you come back here when the payment is sent.'),
            [],
            route('payments.btcpay.start', $request->uuid),
        );
    }
}
