<?php

namespace App\Dns\Bunny;

use App\Dns\Data\ZoneKey;
use App\Dns\DnsError;
use App\Dns\DnsProvider;

/**
 * Bunny DNS, the planned later home for Northname DNS (a migration tool is on the roadmap). A stub for now: it holds
 * the provider's name in `dns_zones.provider`, and every call says it isn't connected, so nothing is published there
 * by mistake. Connecting it means an API key in Admin → Settings and these methods on Bunny's API.
 */
class BunnyDnsProvider implements DnsProvider
{
    public function hasZone(string $zone): bool
    {
        throw $this->notConnected();
    }

    public function createZone(string $zone, array $recordSets): void
    {
        throw $this->notConnected();
    }

    public function replaceRecords(string $zone, array $recordSets): void
    {
        throw $this->notConnected();
    }

    public function recordSets(string $zone): array
    {
        throw $this->notConnected();
    }

    public function deleteZone(string $zone): void
    {
        throw $this->notConnected();
    }

    public function sign(string $zone): ZoneKey
    {
        throw $this->notConnected();
    }

    public function unsign(string $zone): void
    {
        throw $this->notConnected();
    }

    private function notConnected(): DnsError
    {
        return DnsError::permanent(DnsError::NOT_SUPPORTED, 'Bunny DNS is not connected yet: zones can only be published on PowerDNS.');
    }
}
