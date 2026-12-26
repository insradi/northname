<?php

namespace App\Checkout\Fraud;

use App\Enums\OrderRiskStatus;

/**
 * What screening made of one order (P47): the total, every signal behind it, and whether it needs a person.
 */
final readonly class RiskAssessment
{
    /**
     * @param  list<RiskSignal>  $signals
     */
    public function __construct(
        public int $score,
        public array $signals,
        public OrderRiskStatus $status,
    ) {}

    public function needsReview(): bool
    {
        return $this->status === OrderRiskStatus::Review;
    }

    /**
     * @return list<array{key: string, points: int, detail: string}>
     */
    public function toArray(): array
    {
        return array_map(fn (RiskSignal $signal): array => $signal->toArray(), $this->signals);
    }
}
