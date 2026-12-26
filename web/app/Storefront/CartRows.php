<?php

namespace App\Storefront;

use App\Enums\OrderItemType;
use App\Models\Account;
use App\Models\Cart;
use App\Models\CartItem;
use App\Pricing\PriceSnapshot;
use App\Pricing\Quote;
use App\Promotions\Discounts;
use App\Promotions\PricedLine;
use App\Promotions\PromoTexts;

/**
 * What the cart and the checkout show of a cart (P71): the same prices, with the same discounts, in both.
 *
 * @phpstan-type Line array{item: CartItem, quote: Quote|null}
 */
class CartRows
{
    public function __construct(
        private readonly PriceSnapshot $prices,
        private readonly Discounts $discounts,
    ) {}

    /**
     * Each item with its price of today, less what the cart's promo codes take off.
     *
     * @return list<Line>
     */
    public function lines(?Cart $cart, ?Account $account = null): array
    {
        if ($cart === null) {
            return [];
        }

        $lines = [];

        foreach ($cart->items()->with('tld')->orderBy('id')->get() as $item) {
            $lines[] = ['item' => $item, 'quote' => $this->prices->forCartItem($item)];
        }

        $codes = $cart->promoCodes()->get();
        $less = $codes->isEmpty() ? [] : $this->discounts->apply(self::priced($lines), $codes, $account ?? $cart->account()->first());

        return array_map(fn (array $line, int $key): array => ['item' => $line['item'], 'quote' => $less[$key] ?? $line['quote']], $lines, array_keys($lines));
    }

    /**
     * @param  list<Line>  $lines
     * @return list<array{id: int, domain: string, transfer: bool, years: ?int, price_cents: ?int, list_cents: ?int, changed_from: ?int, renewal_cents: ?int}>
     */
    public function rows(array $lines): array
    {
        return array_map(function (array $line): array {
            ['item' => $item, 'quote' => $quote] = $line;
            $list = $quote?->listCents();

            return [
                'id' => $item->id,
                'domain' => (string) $item->domain_name,
                'transfer' => $item->type === OrderItemType::Transfer,
                'years' => $item->years,
                'price_cents' => $quote?->priceCents,
                // Without the promo codes.
                'list_cents' => $list,
                'changed_from' => $list !== null && $list !== $item->price_cents ? $item->price_cents : null,
                // What a year costs after this period, so the first-year price is never the whole story (P72).
                'renewal_cents' => $item->tld === null ? null : $this->discounts->yearly($item->tld, $quote?->discount?->lasting() ?? []),
            ];
        }, $lines);
    }

    /**
     * The codes in a cart: what each takes off now, or why it takes nothing off.
     *
     * @param  list<Line>  $lines
     * @return list<array{id: int, code: string, text: string, cents: int}>
     */
    public function codes(?Cart $cart, array $lines, ?Account $account = null): array
    {
        $rows = [];

        foreach ($cart?->promoCodes()->get() ?? [] as $code) {
            $cents = array_sum(array_map(fn (array $line): int => $line['quote']?->discount?->by($code) ?? 0, $lines));
            $rows[] = [
                'id' => $code->id,
                'code' => $code->code,
                'text' => $cents > 0 ? PromoTexts::gives($code) : PromoTexts::useless($code, self::priced($lines), $account),
                'cents' => $cents,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<Line>  $lines
     * @return array<int, PricedLine>
     */
    private static function priced(array $lines): array
    {
        $priced = [];

        foreach ($lines as $key => ['item' => $item, 'quote' => $quote]) {
            $action = PriceSnapshot::actionFor($item->type);

            if ($item->tld !== null && $quote !== null && $action !== null) {
                $priced[$key] = new PricedLine($item->tld, $action, $quote);
            }
        }

        return $priced;
    }
}
