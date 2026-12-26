<?php

namespace App\Dns\Fake;

use App\Dns\Data\RecordSet;
use App\Dns\Data\ZoneKey;
use App\Dns\DnsError;
use App\Dns\DnsProvider;
use App\Registry\Data\DnskeyData;

/**
 * In-memory DNS provider for tests (P41). It behaves like the PowerDNS adapter: only its own zones are changed, the
 * reserved zones never, and signing makes one key (derived from the zone name, so it is the same every run). Tests
 * can hand a zone to someone else, queue failures and count calls.
 */
class FakeDnsProvider implements DnsProvider
{
    /** @var array<string, array{owner: string, sets: array<string, RecordSet>, key: ?ZoneKey, serial: int}> */
    private array $zones = [];

    /** @var array<string, list<DnsError>> */
    private array $failures = [];

    /** @var list<array{method: string, zone: string}> */
    private array $calls = [];

    /**
     * A zone that is on the provider but isn't this app's (another environment's, or one made by hand).
     */
    public function takenBy(string $zone, string $owner = 'someone-else'): static
    {
        $this->zones[$zone] = ['owner' => $owner, 'sets' => [], 'key' => null, 'serial' => 1];

        return $this;
    }

    public function failNext(string $method, DnsError $error): static
    {
        $this->failures[$method][] = $error;

        return $this;
    }

    public function callCount(string $method): int
    {
        return count(array_filter($this->calls, fn (array $call): bool => $call['method'] === $method));
    }

    public function has(string $zone): bool
    {
        return isset($this->zones[$zone]) && $this->zones[$zone]['owner'] === 'app';
    }

    public function isSigned(string $zone): bool
    {
        return ($this->zones[$zone]['key'] ?? null) !== null;
    }

    public function serial(string $zone): int
    {
        return $this->zones[$zone]['serial'] ?? 0;
    }

    /**
     * The zone's records as lines ("www A 300 192.0.2.1"), sorted, for comparing in tests.
     *
     * @return list<string>
     */
    public function lines(string $zone): array
    {
        $lines = [];

        foreach ($this->zones[$zone]['sets'] ?? [] as $set) {
            foreach ($set->contents as $content) {
                $lines[] = "{$set->name} {$set->type->value} {$set->ttl} {$content}";
            }
        }

        sort($lines);

        return $lines;
    }

    /**
     * The key signing would make for a zone, for tests that need it before signing.
     */
    public static function keyFor(string $zone): ZoneKey
    {
        $dnskey = new DnskeyData(257, 13, base64_encode(hash('sha512', 'fake-dns-key:'.$zone, true)));

        return new ZoneKey($dnskey, $dnskey->ds($zone));
    }

    public function hasZone(string $zone): bool
    {
        $this->begin('hasZone', $zone);

        return $this->ours($zone);
    }

    public function createZone(string $zone, array $recordSets): void
    {
        $this->begin('createZone', $zone);

        if (! $this->ours($zone)) {
            $this->zones[$zone] = ['owner' => 'app', 'sets' => [], 'key' => null, 'serial' => 0];
        }

        $this->store($zone, $recordSets);
    }

    public function replaceRecords(string $zone, array $recordSets): void
    {
        $this->begin('replaceRecords', $zone);

        if (! $this->ours($zone)) {
            throw DnsError::permanent(DnsError::NO_ZONE, "The fake provider has no zone {$zone} to change.");
        }

        $this->store($zone, $recordSets);
    }

    public function recordSets(string $zone): array
    {
        $this->begin('recordSets', $zone);

        return $this->ours($zone) ? array_values($this->zones[$zone]['sets']) : [];
    }

    public function deleteZone(string $zone): void
    {
        $this->begin('deleteZone', $zone);

        if ($this->ours($zone)) {
            unset($this->zones[$zone]);
        }
    }

    public function sign(string $zone): ZoneKey
    {
        $this->begin('sign', $zone);

        if (! $this->ours($zone)) {
            throw DnsError::permanent(DnsError::NO_ZONE, "The fake provider has no zone {$zone} to sign.");
        }

        $key = $this->zones[$zone]['key'];

        if ($key === null) {
            $key = self::keyFor($zone);
            $this->zones[$zone]['key'] = $key;
            $this->zones[$zone]['serial']++;
        }

        return $key;
    }

    public function unsign(string $zone): void
    {
        $this->begin('unsign', $zone);

        if ($this->ours($zone) && $this->zones[$zone]['key'] !== null) {
            $this->zones[$zone]['key'] = null;
            $this->zones[$zone]['serial']++;
        }
    }

    /**
     * @param  list<RecordSet>  $recordSets
     */
    private function store(string $zone, array $recordSets): void
    {
        $sets = [];

        foreach ($recordSets as $set) {
            $sets[$set->key()] = $set;
        }

        $this->zones[$zone]['sets'] = $sets;
        $this->zones[$zone]['serial']++;
    }

    private function ours(string $zone): bool
    {
        $this->guardReserved($zone);

        if (! isset($this->zones[$zone])) {
            return false;
        }

        if ($this->zones[$zone]['owner'] !== 'app') {
            throw DnsError::permanent(DnsError::ZONE_TAKEN, "The fake provider's zone {$zone} belongs to {$this->zones[$zone]['owner']}.");
        }

        return true;
    }

    private function guardReserved(string $zone): void
    {
        foreach (config()->array('northname.dns.reserved_zones') as $reserved) {
            if (is_string($reserved) && ($zone === $reserved || str_ends_with($zone, '.'.$reserved))) {
                throw DnsError::permanent(DnsError::RESERVED, "{$zone} is one of Northname's own zones.");
            }
        }
    }

    private function begin(string $method, string $zone): void
    {
        $this->calls[] = ['method' => $method, 'zone' => $zone];
        $queue = $this->failures[$method] ?? [];

        if ($queue === []) {
            return;
        }

        $error = array_shift($queue);
        $this->failures[$method] = $queue;

        throw $error;
    }
}
