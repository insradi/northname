<?php

namespace App\Pricing;

use App\Enums\PriceAction;
use App\Models\Tld;

interface PriceQuoter
{
    /**
     * Customer price for the whole period, or null when the ending isn't for sale for this action and period
     * (no cost known, no active price rule: nothing is ever sold at cost by accident; or a registration where the registry gives
     * out no new names).
     */
    public function quote(Tld $tld, PriceAction $action, int $years): ?Quote;

    /**
     * Every period that can be ordered for this action, keyed by years.
     *
     * @return array<int, Quote>
     */
    public function quotes(Tld $tld, PriceAction $action): array;
}
