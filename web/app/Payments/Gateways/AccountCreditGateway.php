<?php

namespace App\Payments\Gateways;

use App\Billing\Ledger;
use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\PaymentRequest;
use App\Payments\Contracts\Gateway;
use App\Payments\PaymentInstructions;

/**
 * Paying from the account's credit (P31). Checkout pays such a request at once (PaymentSettlement::payFromCredit), so
 * it is offered only when the balance covers the whole order.
 */
class AccountCreditGateway implements Gateway
{
    public function __construct(private readonly Ledger $ledger) {}

    public function key(): PaymentGateway
    {
        return PaymentGateway::AccountCredit;
    }

    public function isAvailable(?Account $account = null, int $amountCents = 0): bool
    {
        return $account !== null && $amountCents > 0 && $this->ledger->balance($account) >= $amountCents;
    }

    public function canTopUp(): bool
    {
        return false;
    }

    public function paymentHours(): int
    {
        return config()->integer('northname.checkout.payment_hours');
    }

    public function prepare(PaymentRequest $request): void {}

    public function instructions(PaymentRequest $request): PaymentInstructions
    {
        return new PaymentInstructions(__('Paid from your account credit.'));
    }
}
