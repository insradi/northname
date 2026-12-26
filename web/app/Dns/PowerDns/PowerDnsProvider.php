<?php

namespace App\Dns\PowerDns;

use App\Dns\Data\RecordSet;
use App\Dns\Data\ZoneKey;
use App\Dns\DnsError;
use App\Dns\DnsProvider;
use App\Enums\DnsRecordType;
use App\Registry\Data\DnskeyData;
use App\Registry\Data\DsData;

/**
 * Zones on Northname's own PowerDNS (P41, infra/scripts/05, 06, 21). server is the hidden primary; ns1 and ns2 are
 * secondaries that take every zone from the catalog zone and delete it when it leaves. So a zone made here is:
 *
 * - a member of the catalog (`northname.dns.powerdns.catalog`), which is how ns1 and ns2 learn about it;
 * - marked with this environment's account name, because staging and production share this PowerDNS: a zone with
 *   another account (or none, like the shop's own domain) is never changed or deleted;
 * - SOA-EDIT INCEPTION-EPOCH, so the serial moves at least weekly and the secondaries fetch fresh signatures, and
 *   SOA-EDIT-API EPOCH, so every change through the API raises the serial;
 * - allowed to transfer with the TSIG key, which also signs its NOTIFY messages (ns1/ns2 accept no other).
 *
 * Signing adds one ECDSA P-256 key (a CSK, like the shop's own domain has) and raises the serial, because PowerDNS doesn't when
 * keys change, and without a new serial the secondaries would keep serving the unsigned copy.
 */
class PowerDnsProvider implements DnsProvider
{
    /** Made by the signer or by PowerDNS itself, never by the app. */
    private const SIGNER_TYPES = ['SOA', 'DNSKEY', 'RRSIG', 'NSEC', 'NSEC3', 'NSEC3PARAM', 'CDS', 'CDNSKEY'];

    public function __construct(private readonly PowerDnsApi $api) {}

    public function hasZone(string $zone): bool
    {
        $this->guardReserved($zone);

        return $this->ours($zone) !== null;
    }

    public function createZone(string $zone, array $recordSets): void
    {
        $this->guardReserved($zone);

        if ($this->ours($zone) !== null) {
            $this->replaceRecords($zone, $recordSets);

            return;
        }

        $sets = [$this->soaSet($zone, time())];

        foreach ($recordSets as $set) {
            $sets[] = $this->rrset($zone, $set);
        }

        $this->api->post($this->zones().'?rrsets=false', [
            'name' => $this->fqdn($zone),
            'kind' => 'Master',
            'catalog' => $this->fqdn(config()->string('northname.dns.powerdns.catalog')),
            'account' => $this->account(),
            'soa_edit' => 'INCEPTION-EPOCH',
            'soa_edit_api' => 'EPOCH',
            'api_rectify' => true,
            'master_tsig_key_ids' => [$this->fqdn(config()->string('northname.dns.powerdns.tsig_key'))],
            'rrsets' => $sets,
        ]);

        $this->notify($zone);
    }

    public function replaceRecords(string $zone, array $recordSets): void
    {
        $this->guardReserved($zone);
        $data = $this->ours($zone) ?? throw DnsError::permanent(DnsError::NO_ZONE, "PowerDNS has no zone {$zone} to change.");

        $current = [];
        $changes = [];

        foreach ($this->rrsetsIn($data) as [$name, $type, $set]) {
            if ($set === null) {
                // Not a record the app makes (added by hand): the app's records are the whole zone.
                $changes[] = ['name' => $name, 'type' => $type, 'changetype' => 'DELETE'];

                continue;
            }

            $current[$set->key()] = $set;
        }

        $wanted = [];

        foreach ($recordSets as $set) {
            $wanted[$set->key()] = true;
            $there = $current[$set->key()] ?? null;

            if ($there === null || ! $there->sameAs($set)) {
                $changes[] = $this->rrset($zone, $set) + ['changetype' => 'REPLACE'];
            }
        }

        foreach ($current as $key => $set) {
            if (! isset($wanted[$key])) {
                $changes[] = ['name' => $this->owner($zone, $set->name), 'type' => $set->type->value, 'changetype' => 'DELETE'];
            }
        }

        if ($changes === []) {
            return;
        }

        $this->api->patch($this->zone($zone), ['rrsets' => $changes]);
        $this->notify($zone);
    }

    public function recordSets(string $zone): array
    {
        $this->guardReserved($zone);
        $data = $this->ours($zone);
        $sets = [];

        foreach ($data === null ? [] : $this->rrsetsIn($data) as [, , $set]) {
            if ($set !== null) {
                $sets[] = $set;
            }
        }

        return $sets;
    }

    public function deleteZone(string $zone): void
    {
        $this->guardReserved($zone);

        if ($this->ours($zone) === null) {
            return;
        }

        // Leaving the catalog is what makes ns1 and ns2 delete their copies.
        $this->api->delete($this->zone($zone));
    }

    public function sign(string $zone): ZoneKey
    {
        $this->guardReserved($zone);
        $data = $this->ours($zone) ?? throw DnsError::permanent(DnsError::NO_ZONE, "PowerDNS has no zone {$zone} to sign.");
        $key = $this->activeKey($zone);

        if ($key !== null) {
            return $key;
        }

        $this->api->post($this->zone($zone).'/cryptokeys', [
            'keytype' => 'csk',
            'active' => true,
            'published' => true,
            'algorithm' => 'ECDSAP256SHA256',
        ]);
        $this->api->put($this->zone($zone).'/rectify');
        $this->raiseSerial($zone, $data);

        return $this->activeKey($zone) ?? throw DnsError::retryable(DnsError::REJECTED, "PowerDNS made no usable key for {$zone}.");
    }

    public function unsign(string $zone): void
    {
        $this->guardReserved($zone);
        $data = $this->ours($zone);

        if ($data === null) {
            return;
        }

        $removed = false;

        foreach ($this->api->get($this->zone($zone).'/cryptokeys') ?? [] as $key) {
            $id = is_array($key) ? ($key['id'] ?? null) : null;

            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $removed = $this->api->delete($this->zone($zone).'/cryptokeys/'.$id) || $removed;
            }
        }

        if ($removed) {
            $this->raiseSerial($zone, $data);
        }
    }

    /**
     * The zone as PowerDNS has it, if it is this environment's. Another's zone is never touched.
     *
     * @return array<array-key, mixed>|null
     */
    private function ours(string $zone): ?array
    {
        $data = $this->api->get($this->zone($zone));

        if ($data === null) {
            return null;
        }

        $account = is_string($data['account'] ?? null) ? $data['account'] : '';

        if ($account !== $this->account()) {
            throw DnsError::permanent(
                DnsError::ZONE_TAKEN,
                sprintf('PowerDNS already has a zone %s, belonging to "%s" rather than %s, so it was left alone.', $zone, $account === '' ? 'nobody' : $account, $this->account()),
            );
        }

        return $data;
    }

    private function guardReserved(string $zone): void
    {
        foreach (config()->array('northname.dns.reserved_zones') as $reserved) {
            if (is_string($reserved) && ($zone === $reserved || str_ends_with($zone, '.'.$reserved))) {
                throw DnsError::permanent(DnsError::RESERVED, "{$zone} is one of Northname's own zones, which the app never changes.");
            }
        }
    }

    /**
     * Every record set in the zone except the signer's: its owner name and type as PowerDNS writes them, and the set
     * itself when it is one the app makes (null for a type or name it doesn't).
     *
     * @param  array<array-key, mixed>  $data
     * @return list<array{0: string, 1: string, 2: ?RecordSet}>
     */
    private function rrsetsIn(array $data): array
    {
        $zone = is_string($data['name'] ?? null) ? strtolower(rtrim($data['name'], '.')) : '';
        $found = [];

        foreach (is_array($data['rrsets'] ?? null) ? $data['rrsets'] : [] as $rrset) {
            if (! is_array($rrset) || ! is_string($rrset['type'] ?? null) || ! is_string($rrset['name'] ?? null)) {
                continue;
            }

            if (in_array($rrset['type'], self::SIGNER_TYPES, true)) {
                continue;
            }

            $type = DnsRecordType::tryFrom($rrset['type']);
            $name = $this->relative($zone, $rrset['name']);
            $contents = [];

            foreach (is_array($rrset['records'] ?? null) ? $rrset['records'] : [] as $record) {
                if (is_array($record) && is_string($record['content'] ?? null) && ($record['disabled'] ?? false) !== true) {
                    $contents[] = $record['content'];
                }
            }

            $set = $type === null || $name === null
                ? null
                : new RecordSet($name, $type, is_int($rrset['ttl'] ?? null) ? $rrset['ttl'] : 0, $contents);

            $found[] = [$rrset['name'], $rrset['type'], $set];
        }

        return $found;
    }

    /**
     * @return array{name: string, type: string, ttl: int, records: list<array{content: string, disabled: bool}>}
     */
    private function rrset(string $zone, RecordSet $set): array
    {
        return [
            'name' => $this->owner($zone, $set->name),
            'type' => $set->type->value,
            'ttl' => $set->ttl,
            'records' => array_map(fn (string $content): array => ['content' => $content, 'disabled' => false], $set->contents),
        ];
    }

    /**
     * @return array{name: string, type: string, ttl: int, records: list<array{content: string, disabled: bool}>}
     */
    private function soaSet(string $zone, int $serial): array
    {
        $soa = sprintf(
            '%s %s %d 10800 3600 604800 3600',
            $this->fqdn(config()->string('northname.dns.powerdns.soa_primary')),
            $this->fqdn(config()->string('northname.dns.powerdns.soa_hostmaster')),
            $serial,
        );

        return [
            'name' => $this->fqdn($zone),
            'type' => 'SOA',
            'ttl' => 3600,
            'records' => [['content' => $soa, 'disabled' => false]],
        ];
    }

    /**
     * A new serial, higher than the one there and at least the current time, so the secondaries fetch the zone again.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function raiseSerial(string $zone, array $data): void
    {
        $serial = is_int($data['serial'] ?? null) ? $data['serial'] : 0;

        $this->api->patch($this->zone($zone), ['rrsets' => [$this->soaSet($zone, max($serial + 1, time())) + ['changetype' => 'REPLACE']]]);
        $this->notify($zone);
    }

    private function activeKey(string $zone): ?ZoneKey
    {
        foreach ($this->api->get($this->zone($zone).'/cryptokeys') ?? [] as $key) {
            if (! is_array($key) || ($key['active'] ?? false) !== true || ! is_string($key['dnskey'] ?? null)) {
                continue;
            }

            $dnskey = DnskeyData::fromPresentation($key['dnskey']);

            // The registry points at the key with the secure entry point flag (257).
            if ($dnskey === null || ($dnskey->flags & 1) !== 1) {
                continue;
            }

            return new ZoneKey($dnskey, $this->sha256Ds($zone, $dnskey, is_array($key['ds'] ?? null) ? $key['ds'] : []));
        }

        return null;
    }

    /**
     * The SHA-256 DS record PowerDNS lists for the key, or the same worked out here.
     *
     * @param  array<array-key, mixed>  $listed
     */
    private function sha256Ds(string $zone, DnskeyData $dnskey, array $listed): DsData
    {
        foreach ($listed as $ds) {
            $parts = is_string($ds) ? (preg_split('/\s+/', trim($ds)) ?: []) : [];

            if (count($parts) === 4 && $parts[2] === '2' && ctype_digit($parts[0]) && ctype_digit($parts[1]) && ctype_xdigit($parts[3])) {
                return new DsData((int) $parts[0], (int) $parts[1], 2, $parts[3], $dnskey);
            }
        }

        return $dnskey->ds($zone);
    }

    /**
     * Sends NOTIFY at once instead of waiting for PowerDNS's next check. A failure only delays the secondaries.
     */
    private function notify(string $zone): void
    {
        try {
            $this->api->put($this->zone($zone).'/notify');
        } catch (DnsError) {
            // The secondaries still refresh on their own schedule.
        }
    }

    private function owner(string $zone, string $name): string
    {
        return $name === '@' ? $this->fqdn($zone) : $this->fqdn($name.'.'.$zone);
    }

    private function relative(string $zone, string $fqdn): ?string
    {
        $name = strtolower(rtrim($fqdn, '.'));

        if ($name === $zone) {
            return '@';
        }

        return $zone !== '' && str_ends_with($name, '.'.$zone) ? substr($name, 0, -strlen('.'.$zone)) : null;
    }

    private function account(): string
    {
        return config()->string('northname.dns.powerdns.account');
    }

    private function zones(): string
    {
        return 'servers/'.rawurlencode(config()->string('northname.dns.powerdns.server')).'/zones';
    }

    private function zone(string $zone): string
    {
        return $this->zones().'/'.rawurlencode($this->fqdn($zone));
    }

    private function fqdn(string $name): string
    {
        return rtrim($name, '.').'.';
    }
}
