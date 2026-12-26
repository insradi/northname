<?php

namespace App\Promotions;

use App\Enums\PriceAction;
use App\Enums\PromoCodeState;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Pricing\PriceQuoter;

/**
 * Where promo codes sell below cost (P71): for each ending and each kind of order, what one year would cost with the codes that
 * can be used now or later. A code may go below the usual margin, that is what it is for; below cost is for staff to know.
 *
 * Codes that may be combined are taken together, as somebody would. Admin-facing: English only.
 */
class PromoLosses
{
    public function __construct(
        private readonly PriceQuoter $prices,
        private readonly Discounts $discounts,
    ) {}

    /**
     * @param  iterable<PromoCode>|null  $codes  Only these; null for every code that isn't over
     * @return list<PromoLoss> The largest loss first
     */
    public function find(?iterable $codes = null): array
    {
        $codes ??= PromoCode::query()->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (PromoCode $code): bool => in_array($code->state(), [PromoCodeState::Open, PromoCodeState::NotYet], true));
        $losses = [];

        foreach ($this->ways($codes) as $way) {
            foreach (PromoCode::ACTIONS as $action) {
                $able = array_values(array_filter($way, fn (PromoCode $code): bool => in_array($action->value, $code->actions, true)));

                if ($able !== []) {
                    array_push($losses, ...$this->losing($action, $able));
                }
            }
        }

        usort($losses, fn (PromoLoss $a, PromoLoss $b): int => [$a->marginCents(), $a->ending] <=> [$b->marginCents(), $b->ending]);

        return $losses;
    }

    /**
     * Each code that stands alone, and all that may be combined.
     *
     * @param  iterable<PromoCode>  $codes
     * @return list<non-empty-list<PromoCode>>
     */
    private function ways(iterable $codes): array
    {
        $ways = [];
        $together = [];

        foreach ($codes as $code) {
            if ($code->combines) {
                $together[] = $code;
            } else {
                $ways[] = [$code];
            }
        }

        return $together === [] ? $ways : [...$ways, $together];
    }

    /**
     * @param  non-empty-list<PromoCode>  $codes
     * @return list<PromoLoss>
     */
    private function losing(PriceAction $action, array $codes): array
    {
        $losses = [];
        // Without a list of endings a code is for all of them.
        $endings = array_any($codes, fn (PromoCode $code): bool => ($code->endings ?? []) === []) ? null : array_merge(...array_map(fn (PromoCode $code): array => $code->endings ?? [], $codes));

        foreach (Tld::query()->where('is_active', true)->when($endings !== null, fn ($query) => $query->whereIn('name', $endings ?? []))->orderBy('name')->get() as $tld) {
            $quote = $this->prices->quote($tld, $action, 1);
            $covering = array_values(array_filter($codes, fn (PromoCode $code): bool => $code->covers($tld->name, $action)));

            if ($quote === null || $covering === []) {
                continue;
            }

            // As if the domain had them already: whether a code has begun doesn't matter here, nor how often it can be used.
            $quote = $this->discounts->apply([new PricedLine($tld, $action, $quote, $covering)])[0];

            if ($quote->discount !== null && $quote->marginCents() < 0) {
                $losses[] = new PromoLoss($quote->discount->names(), $tld->name, $action, $quote->costCents, $quote->priceCents);
            }
        }

        return $losses;
    }
}
