<?php

namespace App\Payments\Contracts;

use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\PaymentRequest;
use App\Payments\PaymentInstructions;

/**
 * One way to pay (the plan's "PaymentGateway interface"; the enum of the same name is the stored key).
 *
 * A payment request's life: checkout or a credit top-up creates it open and calls prepare(); the customer follows
 * instructions(); money that arrives is recorded through PaymentSettlement, which marks the request paid and the order
 * paid, or moves the money to account credit when the request is no longer open. Unpaid requests expire with their
 * order (orders:expire). Adapters register in AppServiceProvider with Gateways::extend().
 */
interface Gateway
{
    public function key(): PaymentGateway;

    /**
     * Whether a customer can choose this method now: its settings are complete, and for account credit, the balance
     * covers the amount.
     */
    public function isAvailable(?Account $account = null, int $amountCents = 0): bool;

    /**
     * Whether it can be used to add account credit (account credit itself can't).
     */
    public function canTopUp(): bool;

    /**
     * How long the customer has to pay.
     */
    public function paymentHours(): int;

    /**
     * Called once, in the transaction that creates the request: set the reference, create the gateway's invoice, …
     */
    public function prepare(PaymentRequest $request): void;

    /**
     * What the customer needs to pay the request, in their language.
     */
    public function instructions(PaymentRequest $request): PaymentInstructions;
}
