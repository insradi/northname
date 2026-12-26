<?php

namespace App\ClientArea;

use App\Billing\InsufficientCredit;
use App\Checkout\PaymentMethods;
use App\Enums\ApiErrorCode;
use App\Enums\DomainStatus;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\Domain;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Pricing\PriceQuoter;
use App\Pricing\Quote;
use App\Promotions\Discounts;
use App\Promotions\PricedLine;
use App\Promotions\PromoProblem;
use App\Promotions\PromoTexts;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use LogicException;

/**
 * Renewing a domain from the client area (P40): an order with one renew item, priced from the catalogue and paid
 * like any other order (RenewalOrders). Paying starts the renewal (OrderFulfilment queues a renew operation carrying
 * the current expiry date, so a repeated attempt can never add a second period). Paying from account credit renews
 * at once. Automatic renewal (P42, App\Renewals\AutoRenewals) places the same order with no user.
 *
 * A renewal is not screened for fraud (P47): the name is already registered to this account, and screening exists
 * to stop new registrations.
 *
 * Its prices are those of today less the discount the domain has on every renewal, and less what a promo code takes off that
 * the customer gives with the order (P71).
 */
class DomainRenewals
{
    public function __construct(
        private readonly PriceQuoter $prices,
        private readonly PaymentMethods $methods,
        private readonly RenewalOrders $orders,
        private readonly DomainActions $actions,
        private readonly Discounts $discounts,
    ) {}

    /**
     * The periods the domain can be renewed for now, with today's price.
     *
     * @param  list<PromoCode>  $codes  Those the customer has given
     * @return array<int, Quote>
     */
    public function options(Domain $domain, array $codes = []): array
    {
        $account = $codes === [] ? null : $domain->account()->first();

        // Each period is a choice of its own, so the last use of a code is good for any of them.
        return array_map(
            fn (Quote $quote): Quote => $this->discounts->apply([$this->line($domain, $quote)], $codes, $account)[0],
            $this->periods($domain),
        );
    }

    /**
     * What each period costs without discounts. Never further than ten years from today, where registries stop.
     *
     * @return array<int, Quote>
     */
    private function periods(Domain $domain): array
    {
        $tld = $domain->tld()->first();
        $expires = $domain->getAttribute('expires_at');

        if ($tld === null || ! $tld->is_active || ! $expires instanceof CarbonInterface || ! $this->renewable($domain)) {
            return [];
        }

        $limit = now()->addYears(config()->integer('northname.client_area.max_years_ahead'));

        return array_filter(
            $this->prices->quotes($tld, PriceAction::Renew),
            fn (Quote $quote, int $years): bool => $expires->copy()->addYears($years)->lessThanOrEqualTo($limit),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * A renewal of the domain at a given price, for working out what promo codes do to it (P71).
     */
    public function line(Domain $domain, Quote $quote): PricedLine
    {
        $domain->loadMissing(['tld', 'promoCodes']);

        return new PricedLine($domain->tld ?? throw new LogicException("{$domain->name} has no ending."), PriceAction::Renew, $quote, array_values($domain->promoCodes->all()));
    }

    /**
     * Active domains, and expired ones still in their grace period. A domain in redemption needs a restore
     * (DomainRestores), and a deleted one is gone.
     */
    public function renewable(Domain $domain): bool
    {
        return $domain->status === DomainStatus::Active || $domain->status === DomainStatus::Expired;
    }

    /**
     * An unpaid renewal (or restore) order for this domain, if one is already waiting.
     */
    public function waitingOrder(Domain $domain): ?Order
    {
        return $this->orders->waiting($domain);
    }

    /**
     * A renewal or restore of the domain that is paid and on its way to the registry.
     */
    public function underway(Domain $domain): bool
    {
        return $this->actions->pending($domain, [RegistryOperationType::Renew, RegistryOperationType::Restore]);
    }

    /**
     * @param  ?PaymentGateway  $gateway  Null only when there is nothing to pay
     * @param  list<PromoCode>  $codes
     *
     * @throws ClientAreaProblem
     */
    public function start(Domain $domain, User $user, int $years, ?PaymentGateway $gateway, ?string $ip = null, array $codes = []): Order
    {
        $account = $domain->account()->firstOrFail();
        $role = $user->roleIn($account);

        if ($role === null || ! $role->managesMoney()) {
            throw new ClientAreaProblem(__('Only the account’s owners and billing members can do this.'), ApiErrorCode::RoleForbidden);
        }

        $quote = $this->quote($domain, $years, $codes);

        // Nobody pays the full price believing that their code counts.
        foreach ($codes as $code) {
            if (($quote->discount?->by($code) ?? 0) === 0) {
                throw new ClientAreaProblem(PromoTexts::useless($code, [$this->line($domain, $quote)], $account), ApiErrorCode::PromoCodeNotValid);
            }
        }

        $gateway = $this->method($account, $gateway, $quote->priceCents);

        try {
            $order = $this->orders->place($domain, $user, OrderItemType::Renew, $years, $quote, $gateway, $this->paymentHours($gateway), ip: $ip);
        } catch (PromoProblem $problem) {
            throw new ClientAreaProblem($problem->getMessage(), ApiErrorCode::PriceChanged);
        } catch (InsufficientCredit) {
            // The balance was spent meanwhile: nothing was saved.
            throw new ClientAreaProblem(__('Your account credit does not cover this order. Choose another payment method.'), ApiErrorCode::InsufficientCredit);
        }

        $user->notify(new OrderPlaced($order));

        return $order;
    }

    /**
     * Several domains in one order (P66). Those that can't be renewed are left out, as the page showed them; if anything
     * has changed since it did, the customer looks again before ordering.
     *
     * @param  iterable<Domain>  $domains
     * @param  ?PaymentGateway  $gateway  Null only when there is nothing to pay
     * @param  int  $shownCents  The total the customer has seen
     * @param  list<PromoCode>  $codes
     *
     * @throws ClientAreaProblem
     */
    public function startMany(Account $account, User $user, iterable $domains, int $years, ?PaymentGateway $gateway, int $shownCents, ?string $ip = null, array $codes = []): Order
    {
        if ($user->roleIn($account)?->managesMoney() !== true) {
            throw new ClientAreaProblem(__('Only the account’s owners and billing members can do this.'), ApiErrorCode::RoleForbidden);
        }

        $own = [];

        foreach ($domains as $domain) {
            if ($domain->account_id === $account->id) {
                $own[$domain->id] = $domain;
            }
        }

        $lines = [];
        $total = 0;

        foreach ($this->quotes($account, $own, $years, $codes) as $id => $quote) {
            if ($quote instanceof Quote) {
                $lines[] = ['domain' => $own[$id], 'quote' => $quote];
                $total += $quote->priceCents;
            }
        }

        if ($lines === []) {
            throw new ClientAreaProblem(__('None of these domains can be renewed right now.'), ApiErrorCode::NotRenewable);
        }

        if ($total !== $shownCents) {
            throw new ClientAreaProblem(__('The total has changed. Check it, and order again.'), ApiErrorCode::PriceChanged);
        }

        $gateway = $this->method($account, $gateway, $total);

        try {
            $order = $this->orders->placeMany($account, $user, OrderItemType::Renew, $years, $lines, $gateway, $this->paymentHours($gateway), ip: $ip);
        } catch (PromoProblem $problem) {
            throw new ClientAreaProblem($problem->getMessage(), ApiErrorCode::PriceChanged);
        } catch (InsufficientCredit) {
            throw new ClientAreaProblem(__('Your account credit does not cover this order. Choose another payment method.'), ApiErrorCode::InsufficientCredit);
        }

        $user->notify(new OrderPlaced($order));

        return $order;
    }

    /**
     * What renewing the domain costs now, for so many years.
     *
     * @param  list<PromoCode>  $codes
     *
     * @throws ClientAreaProblem Why it can't be renewed
     */
    public function quote(Domain $domain, int $years, array $codes = []): Quote
    {
        return $this->discounts->apply([$this->line($domain, $this->regular($domain, $years))], $codes, $codes === [] ? null : $domain->account()->first())[0];
    }

    /**
     * What renewing several domains in one order costs, or why one can't be renewed. A promo code that is good for only some of
     * them goes to those where it takes off the most.
     *
     * @param  iterable<Domain>  $domains
     * @param  list<PromoCode>  $codes
     * @return array<int, Quote|ClientAreaProblem> By the domain's ID
     */
    public function quotes(Account $account, iterable $domains, int $years, array $codes = []): array
    {
        $quotes = [];
        $lines = [];

        foreach ($domains as $domain) {
            try {
                $quotes[$domain->id] = $this->regular($domain, $years);
                $lines[$domain->id] = $this->line($domain, $quotes[$domain->id]);
            } catch (ClientAreaProblem $problem) {
                $quotes[$domain->id] = $problem;
            }
        }

        return array_replace($quotes, $this->discounts->apply($lines, $codes, $account));
    }

    /**
     * @throws ClientAreaProblem Why it can't be renewed
     */
    private function regular(Domain $domain, int $years): Quote
    {
        $name = ['domain' => LocaleFormat::domain($domain->name)];

        if (! $this->renewable($domain)) {
            throw new ClientAreaProblem(__(':domain can’t be renewed online right now. Contact us and we will sort it out.', $name), ApiErrorCode::NotRenewable);
        }

        if ($this->waitingOrder($domain) !== null) {
            throw new ClientAreaProblem(__('A renewal of :domain is already waiting for payment.', $name), ApiErrorCode::ChangePending);
        }

        if ($this->underway($domain)) {
            throw new ClientAreaProblem(__('A renewal of :domain is already on its way to the registry.', $name), ApiErrorCode::ChangePending);
        }

        return $this->periods($domain)[$years] ?? throw new ClientAreaProblem(__(':domain can’t be renewed for that long.', $name), ApiErrorCode::NotRenewable);
    }

    /**
     * How the order is paid; null when there is nothing to pay.
     *
     * @throws ClientAreaProblem
     */
    private function method(Account $account, ?PaymentGateway $gateway, int $cents): ?PaymentGateway
    {
        if ($cents === 0) {
            return null;
        }

        if ($gateway === null) {
            throw new ClientAreaProblem(__('Choose a payment method.'));
        }

        if (! array_key_exists($gateway->value, $this->methods->available($account, $cents))) {
            throw new ClientAreaProblem($gateway === PaymentGateway::AccountCredit
                ? __('Your account credit does not cover this order. Choose another payment method.')
                : __('That payment method is not available. Choose another one.'), $gateway === PaymentGateway::AccountCredit ? ApiErrorCode::InsufficientCredit : null);
        }

        return $gateway;
    }

    private function paymentHours(?PaymentGateway $gateway): int
    {
        return $gateway === null ? config()->integer('northname.checkout.payment_hours') : $this->methods->paymentHours($gateway);
    }
}
