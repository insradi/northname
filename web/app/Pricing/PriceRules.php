<?php

namespace App\Pricing;

use App\Enums\PriceAction;
use App\Models\PriceRule;
use App\Models\Tld;

/**
 * Which markup rule applies: TLD and action > TLD > action > default, then higher priority, then the older rule.
 */
class PriceRules
{
    public function mostSpecific(Tld $tld, PriceAction $action): ?PriceRule
    {
        return PriceRule::query()
            ->where('is_active', true)
            ->where(function ($query) use ($tld): void {
                $query->whereNull('tld_id')->orWhere('tld_id', $tld->id);
            })
            ->where(function ($query) use ($action): void {
                $query->whereNull('action')->orWhere('action', $action->value);
            })
            ->orderByRaw('tld_id is null')
            ->orderByRaw('action is null')
            ->orderByDesc('priority')
            ->orderBy('id')
            ->first();
    }
}
