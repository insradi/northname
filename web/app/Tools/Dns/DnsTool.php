<?php

namespace App\Tools\Dns;

use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\DnsRecordLine;
use App\Health\Dns\Zones;

/**
 * The DNS lookup (P70). It asks the domain's own nameservers, so what it shows is what stands there now and not what some
 * resolver still remembers, and it asks each of them, because a change that has reached only one is a common puzzle.
 */
class DnsTool
{
    /** The types to choose from. */
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SOA', 'CAA', 'SRV', 'DS', 'DNSKEY', 'TLSA', 'HTTPS'];

    /** What is asked when no type is chosen. */
    private const USUAL = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SOA', 'CAA'];

    /** These live in the zone above, or are asked about addresses: a resolver finds them. */
    private const ELSEWHERE = ['DS', 'PTR'];

    public function __construct(
        private readonly DnsLookup $dns,
        private readonly Zones $zones,
    ) {}

    /**
     * @param  string|null  $type  One of TYPES or PTR, or null for the usual ones
     */
    public function look(string $name, ?string $type = null): DnsResult
    {
        $deadline = microtime(true) + config()->integer('northname.tools.budget_seconds');
        $zone = $this->zones->of($name);

        if ($zone === null) {
            return new DnsResult(DnsResult::UNKNOWN, $name, $type);
        }

        $servers = [];
        $first = null;
        $firstAnswer = null;

        foreach (in_array($type, self::ELSEWHERE, true) ? [] : $this->zones->nameservers($zone) as $host => $addresses) {
            $address = $addresses[0] ?? null;

            if ($address === null || microtime(true) > $deadline) {
                $servers[] = new NameserverView($host, $address, $address === null ? NameserverView::NOWHERE : NameserverView::NOT_ASKED);

                continue;
            }

            // For the usual types together, whether they have the same version of the zone says enough.
            $answer = $type === null ? $this->dns->ask($address, $zone, 'SOA') : $this->dns->ask($address, $name, $type);
            $state = match (true) {
                ! $answer->reached() => NameserverView::SILENT,
                ! in_array($answer->status, [DnsAnswer::NOERROR, DnsAnswer::NXDOMAIN], true) || ! $answer->authoritative => NameserverView::REFUSED,
                default => null,
            };

            if ($state === null) {
                $first ??= $address;
                $firstAnswer ??= self::meaning($answer);
                $state = self::meaning($answer) === $firstAnswer ? NameserverView::SAME : NameserverView::OTHER;
            }

            $servers[] = new NameserverView($host, $address, $state);
        }

        [$records, $status] = $this->records($name, $type === null ? self::USUAL : [$type], $first);

        return new DnsResult(
            match (true) {
                $records !== [] => DnsResult::FOUND,
                $status === DnsAnswer::NXDOMAIN => DnsResult::NO_NAME,
                $status === DnsAnswer::NOERROR => DnsResult::NOTHING,
                default => DnsResult::UNKNOWN,
            },
            $name,
            $type,
            $zone,
            $records,
            $servers,
            $first !== null,
        );
    }

    /**
     * The records of a name: from one of its nameservers, or from the resolver when none of them answered. What an alias leads
     * to is always the resolver's to say, because that belongs to somebody else.
     *
     * @param  list<string>  $types
     * @return array{0: list<DnsRecordLine>, 1: string} The records, and what the server said of the name
     */
    private function records(string $name, array $types, ?string $server): array
    {
        $found = [];
        $status = DnsAnswer::TIMEOUT;

        foreach ($types as $type) {
            $answer = $server === null ? $this->dns->resolve($name, $type) : $this->dns->ask($server, $name, $type);
            $status = $status === DnsAnswer::NOERROR ? $status : $answer->status;
            array_push($found, ...$answer->answer);
        }

        $isAlias = array_any($found, fn (DnsRecordLine $record): bool => $record->type === 'CNAME');

        foreach ($isAlias && $server !== null ? array_intersect($types, ['A', 'AAAA', 'MX', 'TXT']) : [] as $type) {
            array_push($found, ...$this->dns->resolve($name, $type)->answer);
        }

        $records = [];

        foreach ($found as $record) {
            $records["{$record->name} {$record->type} {$record->data}"] ??= $record;
        }

        return [array_values($records), $status];
    }

    /**
     * What an answer says, whatever the order of its records and however long each may be remembered.
     */
    private static function meaning(DnsAnswer $answer): string
    {
        $lines = array_map(fn (DnsRecordLine $record): string => "{$record->name} {$record->type} {$record->data}", $answer->answer);
        sort($lines);

        return $answer->status.' '.implode("\n", $lines);
    }
}
