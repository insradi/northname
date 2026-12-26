<?php

namespace App\Promotions;

use App\Enums\PriceAction;
use App\Enums\PromoCodeState;
use App\Models\Account;
use App\Models\OrderItem;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Pricing\PriceQuoter;
use App\Pricing\Quote;

/**
 * What promo codes take off an order (P71).
 *
 * Each domain gets the best its codes allow: all those together that may be combined, or a single one that may not, whichever
 * takes off more. Every code is worked out from the regular price, and a domain never costs less than nothing. A code with a
 * limit counts domains, and is used where it takes off the most.
 *
 * A domain ordered with a code for every year keeps it (keep()): its renewals have the discount without anybody typing it
 * again, also when the code itself has ended since. Those renewals don't count towards the code's limits.
 */
class Discounts
{
    public function __construct(private readonly PriceQuoter $prices) {}

    /**
     * The prices with their discounts taken off.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, PricedLine>  $lines
     * @param  iterable<PromoCode>  $codes  Those the customer has given; one that can't be used now takes nothing off
     * @return array<TKey, Quote>
     */
    public function apply(array $lines, iterable $codes = [], ?Account $account = null): array
    {
        $open = [];
        $left = [];

        foreach ($codes as $code) {
            if ($code->state() === PromoCodeState::Open) {
                $open[] = $code;
                $left[$code->id] = $code->left($account);
            }
        }

        $most = array_map(fn (PricedLine $line): int => $this->best($line, $open, $left)?->cents() ?? 0, $lines);
        // Equal ones stay in the order they came in.
        arsort($most);
        $quotes = array_map(fn (PricedLine $line): Quote => $line->quote, $lines);

        foreach (array_keys($most) as $key) {
            $discount = $this->best($lines[$key], $open, $left);

            if ($discount === null) {
                continue;
            }

            foreach ($discount->parts as $part) {
                $id = $part['code']->id;

                if (! $part['kept'] && $left[$id] !== null) {
                    $left[$id]--;
                }
            }

            $quotes[$key] = $lines[$key]->quote->less($discount);
        }

        return $quotes;
    }

    /**
     * What a year's renewal costs a domain that keeps these codes; null when the ending has no renewal price.
     *
     * @param  list<PromoCode>  $kept
     */
    public function yearly(Tld $tld, array $kept = []): ?int
    {
        $quote = $this->prices->quote($tld, PriceAction::Renew, 1);

        return $quote === null ? null : $this->apply([new PricedLine($tld, PriceAction::Renew, $quote, $kept)])[0]->priceCents;
    }

    /**
     * What a year's renewal costs a domain that was ordered, with what it keeps of the order's codes.
     */
    public function renewalOf(OrderItem $item): ?int
    {
        $item->loadMissing(['tld', 'discounts.promoCode']);
        $kept = [];

        foreach ($item->discounts as $discount) {
            if ($discount->promoCode?->every_year === true) {
                $kept[] = $discount->promoCode;
            }
        }

        return $item->tld === null ? null : $this->yearly($item->tld, $kept);
    }

    /**
     * Holds the codes of an order while it is written, so that two orders at the same moment can't both take the last use.
     * False when one can't be used as often as the order wants any more: then the order costs something else than the customer
     * has seen. The first thing in the order's transaction, or it counts what stood there before the other order.
     *
     * @param  iterable<Quote|null>  $quotes
     */
    public function claim(iterable $quotes, Account $account): bool
    {
        $wanted = [];

        foreach ($quotes as $quote) {
            foreach ($quote->discount->parts ?? [] as $part) {
                if (! $part['kept']) {
                    $wanted[$part['code']->id] = ($wanted[$part['code']->id] ?? 0) + 1;
                }
            }
        }

        if ($wanted === []) {
            return true;
        }

        $codes = PromoCode::query()->whereKey(array_keys($wanted))->orderBy('id')->lockForUpdate()->get();

        return $codes->count() === count($wanted) && $codes->every(
            fn (PromoCode $code): bool => $code->state() === PromoCodeState::Open && ($code->left($account) ?? PHP_INT_MAX) >= $wanted[$code->id],
        );
    }

    /**
     * Writes down with an order's item what its codes took off.
     */
    public function record(OrderItem $item, Quote $quote): void
    {
        foreach ($quote->discount->parts ?? [] as $part) {
            $item->discounts()->create([
                'promo_code_id' => $part['code']->id,
                'code' => $part['code']->code,
                'amount_cents' => $part['cents'],
                'is_kept' => $part['kept'],
            ]);
        }
    }

    /**
     * The registry has done what was ordered: codes for every year now belong to the domain.
     */
    public function keep(OrderItem $item): void
    {
        $lasting = PromoCode::query()
            ->where('every_year', true)
            ->whereIn('id', $item->discounts()->select('promo_code_id'))
            ->pluck('id');

        if ($lasting->isNotEmpty()) {
            $item->domain()->first()?->promoCodes()->syncWithoutDetaching($lasting);
        }
    }

    /**
     * @param  list<PromoCode>  $codes
     * @param  array<int, int|null>  $left  Uses left of each code; null without a limit
     */
    private function best(PricedLine $line, array $codes, array $left): ?Discount
    {
        $usable = [];

        foreach ($line->kept as $code) {
            $usable[$code->id] = [$code, true];
        }

        foreach ($codes as $code) {
            // Typing a code the domain has already changes nothing.
            if (! isset($usable[$code->id]) && $left[$code->id] !== 0 && $code->covers($line->tld->name, $line->action)) {
                $usable[$code->id] = [$code, false];
            }
        }

        $ways = [];
        $together = [];

        foreach ($usable as [$code, $isKept]) {
            $part = ['code' => $code, 'cents' => $code->offCents($line->quote->priceCents, $this->yearCents($line), $line->quote->years), 'kept' => $isKept];

            if ($code->combines) {
                $together[] = $part;
            } else {
                $ways[] = [$part];
            }
        }

        $best = null;

        foreach ([$together, ...$ways] as $way) {
            $discount = self::within($way, $line->quote->priceCents);

            if ($discount !== null && $discount->cents() > ($best?->cents() ?? 0)) {
                $best = $discount;
            }
        }

        return $best;
    }

    /**
     * Never more than the price.
     *
     * @param  list<array{code: PromoCode, cents: int, kept: bool}>  $parts
     */
    private static function within(array $parts, int $priceCents): ?Discount
    {
        $room = $priceCents;
        $fitting = [];

        foreach ($parts as $part) {
            $part['cents'] = min($part['cents'], $room);
            $room -= $part['cents'];

            if ($part['cents'] > 0) {
                $fitting[] = $part;
            }
        }

        return $fitting === [] ? null : new Discount($fitting);
    }

    /**
     * The regular price of one year. Where an ending isn't sold for a single year, its share of the period.
     */
    private function yearCents(PricedLine $line): int
    {
        $years = max(1, $line->quote->years);

        return $years === 1
            ? $line->quote->priceCents
            : $this->prices->quote($line->tld, $line->action, 1)->priceCents ?? intdiv($line->quote->priceCents, $years);
    }
}
