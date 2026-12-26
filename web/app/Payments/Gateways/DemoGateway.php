<?php

namespace App\Payments\Gateways;

use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\PaymentRequest;
use App\Payments\Contracts\Gateway;
use App\Payments\PaymentInstructions;

/**
 * The test payment of a demo (P76). It has a payment page of its own, like PayPal, where whoever tries the shop says what
 * arrives. Only App\Providers\DemoServiceProvider puts it among the gateways, so no other shop can offer it.
 */
class DemoGateway implements Gateway
{
    public function key(): PaymentGateway
    {
        return PaymentGateway::Demo;
    }

    public function isAvailable(?Account $account = null, int $amountCents = 0): bool
    {
        return true;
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
            __('This is a demo, so the payment is made up too. You say on the next page what arrives.'),
            [],
            route('payments.demo.show', $request->uuid),
        );
    }
}
