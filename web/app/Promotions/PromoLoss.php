<?php

namespace App\Promotions;

use App\Enums\PriceAction;

/**
 * One ending that promo codes sell below cost (P71, PromoLosses).
 */
final readonly class PromoLoss
{
    /**
     * @param  string  $codes  "SPRING", or several that may be combined
     */
    public function __construct(
        public string $codes,
        public string $ending,
        public PriceAction $action,
        public int $costCents,
        public int $priceCents,
    ) {}

    public function marginCents(): int
    {
        return $this->priceCents - $this->costCents;
    }
}
