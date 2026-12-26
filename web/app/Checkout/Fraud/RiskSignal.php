<?php

namespace App\Checkout\Fraud;

/**
 * One reason an order looked risky, with what it is worth and what was actually seen (P47).
 *
 * The detail is kept on the order as evidence and shown to staff, so it must be enough to judge the order by and
 * must never carry anything that shouldn't be written down — no identity codes, no card numbers.
 */
final readonly class RiskSignal
{
    public function __construct(
        public string $key,
        public int $points,
        public string $detail,
    ) {}

    /**
     * @return array{key: string, points: int, detail: string}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'points' => $this->points, 'detail' => $this->detail];
    }
}
