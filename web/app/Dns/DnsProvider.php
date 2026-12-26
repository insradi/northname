<?php

namespace App\Dns;

use App\Dns\Data\RecordSet;
use App\Dns\Data\ZoneKey;

/**
 * Where zones on Northname DNS are published (P41): PowerDNS on server today, with ns1 and ns2 as its public
 * secondaries; Bunny DNS is a stub for a later move. Adapters register with DnsProviders::extend().
 *
 * Rules for every implementation:
 * - Zone names are ASCII, lower case, without the trailing dot; record set names are relative, "@" for the zone.
 * - Only zones this app made are ever changed or deleted. Another's zone throws DnsError::ZONE_TAKEN, and the zones in
 *   `northname.dns.reserved_zones` (Northname's own) throw DnsError::RESERVED.
 * - SOA and the DNSSEC records are the provider's own; the record sets given are everything else, the zone's own
 *   NS records included.
 * - Every failure is a DnsError, whose message never contains a credential.
 */
interface DnsProvider
{
    /**
     * Whether the zone is at the provider (and this app's).
     */
    public function hasZone(string $zone): bool;

    /**
     * Creates the zone with these record sets. A zone this app already has is not an error: its records are replaced.
     *
     * @param  list<RecordSet>  $recordSets
     */
    public function createZone(string $zone, array $recordSets): void;

    /**
     * Makes the zone's records exactly these record sets.
     *
     * @param  list<RecordSet>  $recordSets
     */
    public function replaceRecords(string $zone, array $recordSets): void;

    /**
     * @return list<RecordSet> What the provider publishes now, without SOA and the DNSSEC records
     */
    public function recordSets(string $zone): array;

    /**
     * Deleting a zone that isn't there is not an error.
     */
    public function deleteZone(string $zone): void;

    /**
     * Signs the zone, or leaves it signed, and returns its key.
     */
    public function sign(string $zone): ZoneKey;

    /**
     * Removes the zone's keys, so it is served unsigned. Unsigning an unsigned zone is not an error.
     */
    public function unsign(string $zone): void;
}
