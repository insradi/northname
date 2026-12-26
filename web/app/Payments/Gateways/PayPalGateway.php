<?php

namespace App\Payments\Gateways;

use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\PaymentRequest;
use App\Payments\Contracts\Gateway;
use App\Payments\PaymentInstructions;
use App\Settings\Groups\PaymentSettings;

/**
 * PayPal (P32). The PayPal order is created when the customer clicks through (PayPalController::start), not when the
 * request opens: PayPal orders expire within hours, and checkout shouldn't wait on PayPal.
 */
class PayPalGateway implements Gateway
{
    public function __construct(private readonly PaymentSettings $settings) {}

    public function key(): PaymentGateway
    {
        return PaymentGateway::PayPal;
    }

    public function isAvailable(?Account $account = null, int $amountCents = 0): bool
    {
        return filled($this->settings->value('paypal_client_id')) && filled($this->settings->value('paypal_client_secret'));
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
            __('Pay with PayPal. You come back here when the payment is done.'),
            [],
            route('payments.paypal.start', $request->uuid),
        );
    }
}
