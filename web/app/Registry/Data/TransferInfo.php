<?php

namespace App\Registry\Data;

use Carbon\CarbonImmutable;

final readonly class TransferInfo
{
    public function __construct(
        public string $domain,
        public TransferState $state,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $registryId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'domain' => $this->domain,
            'transfer' => $this->state->value,
            'expires_at' => $this->expiresAt?->toIso8601String(),
            'registry_id' => $this->registryId,
        ];
    }
}
