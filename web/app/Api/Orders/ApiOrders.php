<?php

namespace App\Api\Orders;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Checkout\Agreements;
use App\Checkout\Checkout;
use App\ClientArea\DomainRenewals;
use App\Enums\ApiErrorCode;
use App\Enums\ContactType;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Orders\FormerDomain;
use App\Portfolio\TransferList;
use App\Pricing\PriceQuoter;
use App\Pricing\Quote;
use App\Promotions\PromoCodes;
use App\Promotions\PromoProblem;
use App\Promotions\PromoTexts;
use App\Storefront\CartRows;
use App\Storefront\DomainSearchService;
use App\Support\Localization\LocaleFormat;
use App\Whois\WhoisPrivacy;

/**
 * Orders through the customer API (P74). They are the shop's own: Checkout and DomainRenewals place them, with every check a
 * customer's order has, fraud screening too. What a page would have shown first is asked for in the call instead: the price the
 * caller expects, and the keys of what they accept. Paid from account credit only.
 */
class ApiOrders
{
    public function __construct(
        private readonly DomainSearchService $names,
        private readonly PriceQuoter $prices,
        private readonly Checkout $checkout,
        private readonly Agreements $agreements,
        private readonly DomainRenewals $renewals,
        private readonly PromoCodes $promos,
        private readonly CartRows $cart,
    ) {}

    /**
     * New domains.
     */
    public function register(ApiCall $call, ?string $ip): Order
    {
        return $this->place($call, $ip, OrderItemType::Register, function (Tld $tld, array $asked): array {
            $years = is_int($asked['years'] ?? null) ? $asked['years'] : 1;

            return ['years' => $years, 'price_cents' => $this->prices->quote($tld, PriceAction::Register, $years)?->priceCents];
        });
    }

    /**
     * Domains from other registrars, each with its key.
     */
    public function transfer(ApiCall $call, ?string $ip): Order
    {
        return $this->place($call, $ip, OrderItemType::Transfer, fn (Tld $tld, array $asked): array => [
            'years' => TransferList::years($tld),
            'price_cents' => $this->prices->quote($tld, PriceAction::Transfer, 1)?->priceCents,
            'transfer_code' => (string) $asked['transfer_key'],
        ]);
    }

    /**
     * Domains the account has.
     */
    public function renew(ApiCall $call, ?string $ip): Order
    {
        $call->mustManageMoney();
        $years = $call->whole('years', 1);
        $total = 0;

        /** @var array<int, Domain> $domains */
        $domains = [];

        foreach ($call->texts('domains') as $index => $name) {
            $domain = $call->domain($name, "domains.{$index}");
            $domains[$domain->id] = $domain;
        }

        $codes = $this->codes($call);
        $quotes = [];

        foreach ($this->renewals->quotes($call->account, $domains, $years, $codes) as $id => $quote) {
            $quotes[$id] = $quote instanceof Quote ? $quote : ApiProblem::translate(fn (): never => throw $quote);
            $total += $quotes[$id]->priceCents;
        }

        foreach ($codes as $code) {
            if (! array_any($quotes, fn (Quote $quote): bool => ($quote->discount?->by($code) ?? 0) > 0)) {
                $lines = array_map(fn (Domain $domain, Quote $quote) => $this->renewals->line($domain, $quote), $domains, $quotes);

                throw self::uselessCode($code, PromoTexts::useless($code, $lines, $call->account));
            }
        }

        $this->mustAccept($call, []);
        $this->mustExpect($call, $total);

        return ApiProblem::translate(fn (): Order => $this->renewals->startMany($call->account, $call->user, $domains, $years, PaymentGateway::AccountCredit, $total, $ip, $codes));
    }

    /**
     * @param  callable(Tld, array<string, mixed>): array<string, mixed>  $item  What goes into the cart for a name
     */
    private function place(ApiCall $call, ?string $ip, OrderItemType $type, callable $item): Order
    {
        $call->mustManageMoney();
        $contact = $call->contact($call->whole('contact_id'));
        $codes = $this->codes($call);
        $items = [];
        $endings = [];

        foreach ($call->many('domains') as $index => $asked) {
            $asked = is_array($asked) ? $asked : [];
            $typed = is_string($asked['name'] ?? null) ? $asked['name'] : '';
            [$tld, $name] = $this->names->orderable($typed) ?? throw new ApiProblem(ApiErrorCode::NotForSale, "“{$typed}” isn’t a name we can take an order for.", details: ['domain' => $typed]);

            if (isset($items[$name])) {
                throw ApiProblem::invalid(["domains.{$index}.name" => ['It is in the list twice.']]);
            }

            $entry = $item($tld, $asked);

            // Nothing is sold without the price of keeping it (P72).
            if (! is_int($entry['price_cents']) || $this->prices->quote($tld, PriceAction::Renew, 1) === null) {
                throw new ApiProblem(ApiErrorCode::NotForSale, "We don’t sell {$name}, or not for that many years.", details: ['domain' => $name]);
            }

            $obstacle = FormerDomain::obstacle($name, $call->account->id, $type === OrderItemType::Transfer);

            if ($obstacle !== null) {
                throw new ApiProblem(ApiErrorCode::DomainAlreadyHere, $obstacle, details: ['domain' => $name]);
            }

            $items[$name] = ['type' => $type, 'tld_id' => $tld->id, 'domain_name' => $name, 'currency' => 'EUR'] + $entry;
            $endings[$tld->id] = $tld;
        }

        $backends = array_values(array_unique(array_map(fn (Tld $tld): RegistryBackend => $tld->backend, $endings), SORT_REGULAR));
        $hidden = $this->hidden($call, $contact, $endings);
        $this->mustAccept($call, $backends);

        // The checkout places what is in a cart. This one is only for this order, never the customer's own.
        $cart = Cart::create(['expires_at' => now()->addHour()]);

        try {
            $cart->items()->createMany(array_values($items));
            $cart->promoCodes()->attach(array_map(fn (PromoCode $code): int => $code->id, $codes));
            $lines = $this->checkout->lines($cart, $call->account);

            foreach ($this->cart->codes($cart, $lines, $call->account) as $code) {
                if ($code['cents'] === 0) {
                    throw self::uselessCode($code['code'], $code['text']);
                }
            }

            $total = $this->checkout->total($lines);
            $this->mustExpect($call, $total);

            return ApiProblem::translate(fn (): Order => $this->checkout->place($call->account, $call->user, $cart, $contact, $call->texts('accept'), PaymentGateway::AccountCredit, $ip, $hidden, $total));
        } finally {
            $cart->items()->delete();
            $cart->delete();
        }
    }

    /**
     * The promo codes the call names (P71). One that can't be used stops the order: a program that counts on it should know.
     *
     * @return list<PromoCode>
     */
    private function codes(ApiCall $call): array
    {
        $codes = [];

        foreach ($call->texts('promo_codes') as $typed) {
            try {
                $code = $this->promos->find($typed, $call->account);
            } catch (PromoProblem $problem) {
                throw self::uselessCode($typed, $problem->getMessage());
            }

            $codes[$code->id] = $code;
        }

        return array_values($codes);
    }

    private static function uselessCode(PromoCode|string $code, string $why): ApiProblem
    {
        return new ApiProblem(ApiErrorCode::PromoCodeNotValid, $why, details: ['promo_code' => $code instanceof PromoCode ? $code->code : $code]);
    }

    /**
     * Whether the public record is to hide the holder (P67): as asked, else as the shop would. Showing a person takes their yes.
     *
     * @param  array<int, Tld>  $endings
     */
    private function hidden(ApiCall $call, Contact $contact, array $endings): ?bool
    {
        if (! array_any($endings, fn (Tld $tld): bool => WhoisPrivacy::offered($tld))) {
            return null;
        }

        $asked = $call->input['hide_holder'] ?? null;
        $hidden = is_bool($asked) ? $asked : WhoisPrivacy::byDefault($contact->type);

        if (! $hidden && $contact->type === ContactType::Person && ! $call->flag('holder_agrees')) {
            throw new ApiProblem(ApiErrorCode::HolderConsentRequired);
        }

        return $hidden;
    }

    /**
     * @param  list<RegistryBackend>  $backends
     */
    private function mustAccept(ApiCall $call, array $backends): void
    {
        $missing = array_values(array_diff(array_keys($this->agreements->for($backends)), $call->texts('accept')));

        if ($missing !== []) {
            throw new ApiProblem(ApiErrorCode::AgreementsRequired, details: ['missing' => $missing]);
        }
    }

    private function mustExpect(ApiCall $call, int $total): void
    {
        if ($call->whole('total_cents') !== $total) {
            throw new ApiProblem(ApiErrorCode::PriceChanged, 'It costs '.LocaleFormat::money($total).', and the call says '.LocaleFormat::money($call->whole('total_cents')).'.', details: ['total_cents' => $total]);
        }
    }
}
