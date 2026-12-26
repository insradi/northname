<?php

namespace App\Pricing;

use App\Promotions\Discount;

final readonly class Quote
{
    /**
     * @param  int  $priceCents  What the customer pays
     * @param  Discount|null  $discount  What promo codes have taken off that price already (P71)
     */
    public function __construct(
        public int $priceCents,
        public int $costCents,
        public int $years = 1,
        public string $currency = 'EUR',
        public ?Discount $discount = null,
    ) {}

    public function less(Discount $discount): self
    {
        return new self($this->priceCents - $discount->cents(), $this->costCents, $this->years, $this->currency, $discount);
    }

    /**
     * The price without promo codes.
     */
    public function listCents(): int
    {
        return $this->priceCents + ($this->discount?->cents() ?? 0);
    }

    /**
     * What Northname keeps for the whole period.
     */
    public function marginCents(): int
    {
        return $this->priceCents - $this->costCents;
    }

    /**
     * Margin as a share of the price, e.g. 0.25 for 25 %. Null when the price is zero.
     */
    public function marginShare(): ?float
    {
        return $this->priceCents === 0 ? null : $this->marginCents() / $this->priceCents;
    }

    public function perYearCents(): int
    {
        return (int) round($this->priceCents / max(1, $this->years));
    }
}
