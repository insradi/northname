<?php

namespace App\Billing\Income;

use Carbon\CarbonImmutable;

/**
 * One month of an income summary (P54). See IncomeReport for what counts as a sale, a refund and a cost.
 */
final readonly class IncomeMonth
{
    /**
     * @param  array<string, int>  $costByRegistry  Registry backend => wholesale cost of what was delivered
     */
    public function __construct(
        public int $month,
        public int $salesCents,
        public int $refundsCents,
        public array $costByRegistry,
    ) {}

    public function name(): string
    {
        return CarbonImmutable::createFromDate(2000, $this->month, 1)->format('F');
    }

    public function netSalesCents(): int
    {
        return $this->salesCents - $this->refundsCents;
    }

    public function costCents(): int
    {
        return array_sum($this->costByRegistry);
    }

    public function marginCents(): int
    {
        return $this->netSalesCents() - $this->costCents();
    }
}
