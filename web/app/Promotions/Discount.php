<?php

namespace App\Promotions;

use App\Models\PromoCode;

/**
 * What promo codes take off one domain in an order (P71), worked out by Discounts.
 */
final readonly class Discount
{
    /**
     * @param  non-empty-list<array{code: PromoCode, cents: int, kept: bool}>  $parts  `kept`: the domain has it from an earlier order
     */
    public function __construct(public array $parts) {}

    public function cents(): int
    {
        return array_sum(array_column($this->parts, 'cents'));
    }

    /**
     * What one code takes off.
     */
    public function by(PromoCode $code): int
    {
        return array_sum(array_map(fn (array $part): int => $part['code']->is($code) ? $part['cents'] : 0, $this->parts));
    }

    /**
     * "SPRING", or "FRIENDS, SPRING".
     */
    public function names(): string
    {
        return implode(', ', array_map(fn (array $part): string => $part['code']->code, $this->parts));
    }

    /**
     * The codes that go on with every renewal of the domain.
     *
     * @return list<PromoCode>
     */
    public function lasting(): array
    {
        return array_values(array_filter(array_column($this->parts, 'code'), fn (PromoCode $code): bool => $code->every_year));
    }
}
