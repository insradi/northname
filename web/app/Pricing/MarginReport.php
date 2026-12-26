<?php

namespace App\Pricing;

use App\Enums\PriceAction;
use App\Models\Tld;
use App\Models\TldCost;

/**
 * What every active ending earns per action and period, and where that goes wrong: no active rule (the ending can't
 * be sold), a thin margin, or a price at or below cost. A cost sync (P21) can cause the last two overnight.
 */
class MarginReport
{
    public function __construct(private readonly PriceQuoter $prices) {}

    /**
     * @return list<MarginRow>
     */
    public function rows(): array
    {
        $thin = (float) config('northname.pricing.thin_margin_share');
        $rows = [];

        foreach (Tld::query()->where('is_active', true)->orderBy('name')->get() as $tld) {
            foreach (PriceAction::cases() as $action) {
                // No new names, no price for one, and nothing wrong with that.
                if ($action === PriceAction::Register && ! $tld->new_registrations) {
                    continue;
                }

                $costs = TldCost::query()
                    ->where('tld_id', $tld->id)
                    ->where('action', $action->value)
                    ->orderBy('years')
                    ->get();

                foreach ($costs as $cost) {
                    $quote = $this->prices->quote($tld, $action, $cost->years);
                    $share = $quote?->marginShare();

                    $rows[] = new MarginRow(
                        tld: $tld->name,
                        action: $action,
                        years: $cost->years,
                        costCents: $cost->cost_cents,
                        priceCents: $quote?->priceCents,
                        marginCents: $quote?->marginCents(),
                        marginShare: $share,
                        problem: match (true) {
                            $quote === null => MarginRow::NO_RULE,
                            // The registry takes nothing for a .fi or .ax transfer (P66), and a shop needn't either.
                            $cost->cost_cents === 0 && $quote->priceCents === 0 => MarginRow::OK,
                            $quote->marginCents() <= 0 => MarginRow::NEGATIVE,
                            $share !== null && $share < $thin => MarginRow::THIN,
                            default => MarginRow::OK,
                        },
                    );
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<MarginRow>
     */
    public function problems(): array
    {
        return array_values(array_filter($this->rows(), fn (MarginRow $row): bool => $row->isProblem()));
    }
}
