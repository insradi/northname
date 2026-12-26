<?php

namespace App\Registry\Data;

/**
 * What the registry says about transfers away for one domain (P49): the requests it holds, and whether the domain is
 * still in this registrar account (when it isn't, a transfer away has gone through).
 */
final readonly class TransferAwayList
{
    /**
     * @param  list<TransferAway>  $transfers
     */
    public function __construct(
        public string $domain,
        public array $transfers,
        public bool $inAccount = true,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'domain' => $this->domain,
            'in_account' => $this->inAccount,
            'transfers_away' => array_map(fn (TransferAway $transfer): array => [
                'reference' => $transfer->reference,
                'state' => $transfer->state->value,
                'registry_status' => $transfer->registryStatus,
            ], $this->transfers),
        ];
    }
}
