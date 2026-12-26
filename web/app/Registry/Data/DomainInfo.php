<?php

namespace App\Registry\Data;

use Carbon\CarbonImmutable;

final readonly class DomainInfo
{
    /**
     * @param  list<Nameserver>  $nameservers
     * @param  list<DsData>  $dsRecords
     * @param  ?bool  $transferLocked  Null when the registry's answer doesn't say, as Dynadot's to a renewal
     * @param  list<string>  $statuses  Registry status codes, EPP style (ok, clientTransferProhibited, ...)
     * @param  ?bool  $hidden  Whether the holder is kept out of the public record (P67); null when the registry doesn't say
     */
    public function __construct(
        public string $domain,
        public ?string $registryId,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $expiresAt,
        public array $nameservers = [],
        public ?bool $transferLocked = null,
        public array $dsRecords = [],
        public array $statuses = [],
        public ?bool $hidden = null,
    ) {}

    /**
     * What is stored in `registry_operations.response`. Contains nothing secret.
     *
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'domain' => $this->domain,
            'registry_id' => $this->registryId,
            'created_at' => $this->createdAt?->toIso8601String(),
            'expires_at' => $this->expiresAt?->toIso8601String(),
            'nameservers' => array_map(fn (Nameserver $nameserver): string => $nameserver->hostname, $this->nameservers),
            'transfer_locked' => $this->transferLocked,
            'ds_records' => count($this->dsRecords),
            'statuses' => $this->statuses,
        ] + ($this->hidden === null ? [] : ['holder_hidden' => $this->hidden]);
    }
}
