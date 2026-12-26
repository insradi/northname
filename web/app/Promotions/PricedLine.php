<?php

namespace App\Promotions;

use App\Enums\PriceAction;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Pricing\Quote;

/**
 * One domain somebody wants to order, at its regular price, for Discounts to work on (P71).
 */
final readonly class PricedLine
{
    /**
     * @param  list<PromoCode>  $kept  Codes the domain has from an earlier order, for every renewal
     */
    public function __construct(
        public Tld $tld,
        public PriceAction $action,
        public Quote $quote,
        public array $kept = [],
    ) {}
}
