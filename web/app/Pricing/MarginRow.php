<?php

namespace App\Pricing;

use App\Enums\PriceAction;

final readonly class MarginRow
{
    /** Priced with a healthy margin. */
    public const OK = 'ok';

    /** A cost exists but no active rule prices it: the ending can't be sold. */
    public const NO_RULE = 'no_rule';

    /** Priced, but the margin is a small share of the price (config northname.pricing.thin_margin_share). */
    public const THIN = 'thin';

    /** The price is at or below the wholesale cost: every sale loses money. */
    public const NEGATIVE = 'negative';

    public function __construct(
        public string $tld,
        public PriceAction $action,
        public int $years,
        public int $costCents,
        public ?int $priceCents,
        public ?int $marginCents,
        public ?float $marginShare,
        public string $problem,
    ) {}

    public function isProblem(): bool
    {
        return $this->problem !== self::OK;
    }
}
