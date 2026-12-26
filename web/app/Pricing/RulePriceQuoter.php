<?php

namespace App\Pricing;

use App\Enums\PriceAction;
use App\Enums\RoundingMode;
use App\Models\PriceRule;
use App\Models\Tld;
use App\Models\TldCost;

/**
 * Price = wholesale cost + markup of the most specific active rule, at least the minimum margin, then rounded up.
 * Costs are per whole period (`tld_costs.years`), so the price is too.
 */
class RulePriceQuoter implements PriceQuoter
{
    public function __construct(private readonly PriceRules $rules) {}

    public function quote(Tld $tld, PriceAction $action, int $years): ?Quote
    {
        if (self::isOver($tld, $action)) {
            return null;
        }

        $cost = TldCost::query()
            ->where('tld_id', $tld->id)
            ->where('action', $action->value)
            ->where('years', $years)
            ->first();

        if ($cost === null) {
            return null;
        }

        $rule = $this->rules->mostSpecific($tld, $action);

        return $rule === null ? null : $this->price($cost, $rule);
    }

    public function quotes(Tld $tld, PriceAction $action): array
    {
        $rule = self::isOver($tld, $action) ? null : $this->rules->mostSpecific($tld, $action);

        if ($rule === null) {
            return [];
        }

        $quotes = [];

        $costs = TldCost::query()
            ->where('tld_id', $tld->id)
            ->where('action', $action->value)
            ->orderBy('years')
            ->get();

        foreach ($costs as $cost) {
            $quotes[$cost->years] = $this->price($cost, $rule);
        }

        return $quotes;
    }

    /**
     * What nobody gives out any more has no price, so no search, cart or program can order it (P73).
     */
    private static function isOver(Tld $tld, PriceAction $action): bool
    {
        return $action === PriceAction::Register && ! $tld->new_registrations;
    }

    private function price(TldCost $cost, PriceRule $rule): Quote
    {
        $costCents = $cost->cost_cents;
        $price = $costCents + intdiv($costCents * $rule->markup_percent_bp + 5000, 10000) + $rule->markup_fixed_cents;
        $price = max($price, $costCents + $rule->minimum_margin_cents);

        return new Quote($this->round($price, $rule->rounding), $costCents, $cost->years, $cost->currency);
    }

    private function round(int $cents, RoundingMode $mode): int
    {
        return match ($mode) {
            RoundingMode::None => $cents,
            RoundingMode::WholeEuro => (int) (ceil($cents / 100) * 100),
            RoundingMode::EndsIn99 => (int) (ceil(($cents + 1) / 100) * 100) - 1,
        };
    }
}
