<?php

namespace App\ClientArea;

use App\Billing\InsufficientCredit;
use App\Checkout\PaymentMethods;
use App\Enums\DomainStatus;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Models\Domain;
use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Pricing\PriceQuoter;
use App\Pricing\Quote;
use App\Promotions\Discounts;
use App\Promotions\PricedLine;
use App\Support\Localization\LocaleFormat;

/**
 * Bringing a domain back from redemption (P42). A restore is charged as the registry charges it: its restore fee
 * plus a year's renewal, both at today's price, so the domain comes back paid for another year. It is an order like a
 * renewal (RenewalOrders), and paying starts a `restore` operation.
 *
 * Dynadot's and OVH's APIs for restoring haven't been confirmed, so for them the operation waits for staff to restore
 * the domain in the registry's panel (OperationExecutor finishes it on the retry).
 */
class DomainRestores
{
    public function __construct(
        private readonly PriceQuoter $prices,
        private readonly PaymentMethods $methods,
        private readonly RenewalOrders $orders,
        private readonly DomainRenewals $renewals,
        private readonly Discounts $discounts,
    ) {}

    public function restorable(Domain $domain): bool
    {
        return $domain->status === DomainStatus::Redemption;
    }

    /**
     * Today's price of a restore: the restore fee and a year's renewal, or null when either has no price. A discount on every
     * renewal counts for the second part (P71).
     */
    public function quote(Domain $domain): ?Quote
    {
        $tld = $domain->tld()->first();

        if ($tld === null || ! $this->restorable($domain)) {
            return null;
        }

        $restore = $this->prices->quote($tld, PriceAction::Restore, 1);
        $renew = $this->prices->quote($tld, PriceAction::Renew, 1);

        if ($restore === null || $renew === null) {
            return null;
        }

        $renew = $this->discounts->apply([new PricedLine($tld, PriceAction::Renew, $renew, array_values($domain->promoCodes()->get()->all()))])[0];

        return new Quote($restore->priceCents + $renew->priceCents, $restore->costCents + $renew->costCents, discount: $renew->discount);
    }

    /**
     * @throws ClientAreaProblem
     */
    public function start(Domain $domain, User $user, PaymentGateway $gateway, ?string $ip = null): Order
    {
        $account = $domain->account()->firstOrFail();
        $role = $user->roleIn($account);
        $name = LocaleFormat::domain($domain->name);

        if ($role === null || ! $role->managesMoney()) {
            throw new ClientAreaProblem(__('Only the account’s owners and billing members can do this.'));
        }

        if (! $this->restorable($domain)) {
            throw new ClientAreaProblem(__(':domain is not in redemption, so there is nothing to restore.', ['domain' => $name]));
        }

        if ($this->renewals->waitingOrder($domain) !== null) {
            throw new ClientAreaProblem(__('A restore of :domain is already waiting for payment.', ['domain' => $name]));
        }

        if ($this->renewals->underway($domain)) {
            throw new ClientAreaProblem(__('A restore of :domain is already on its way to the registry.', ['domain' => $name]));
        }

        $quote = $this->quote($domain);

        if ($quote === null) {
            throw new ClientAreaProblem(__('Restore prices for this ending are not available right now. Contact us and we will sort it out.'));
        }

        if (! array_key_exists($gateway->value, $this->methods->available($account, $quote->priceCents))) {
            throw new ClientAreaProblem($gateway === PaymentGateway::AccountCredit
                ? __('Your account credit does not cover this order. Choose another payment method.')
                : __('That payment method is not available. Choose another one.'));
        }

        try {
            $order = $this->orders->place($domain, $user, OrderItemType::Restore, 1, $quote, $gateway, $this->methods->paymentHours($gateway), ip: $ip);
        } catch (InsufficientCredit) {
            throw new ClientAreaProblem(__('Your account credit does not cover this order. Choose another payment method.'));
        }

        $user->notify(new OrderPlaced($order));

        return $order;
    }
}
