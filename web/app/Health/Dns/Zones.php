<?php

namespace App\Health\Dns;

use App\Health\HealthContext;

/**
 * Where in the DNS a name belongs (P70): the zone that holds it, and that zone's own nameservers.
 */
class Zones
{
    public function __construct(private readonly DnsLookup $dns) {}

    /**
     * The zone a name is in, whether or not the name itself exists. Null when nobody could say.
     */
    public function of(string $name): ?string
    {
        $labels = explode('.', $name);

        // Every answer names the zone it comes from in its SOA record. A name that is an alias leads elsewhere, so then the
        // name above it is asked.
        for ($tries = 0; $tries < 4 && $labels !== []; $tries++) {
            $answer = $this->dns->resolve(implode('.', $labels), 'SOA');

            if (! $answer->reached()) {
                return null;
            }

            // The name's own nameservers are out of order: then it is a zone of its own, as far as anybody can tell.
            if ($answer->status === DnsAnswer::SERVFAIL) {
                return implode('.', $labels);
            }

            foreach ([...$answer->answer, ...$answer->authority] as $record) {
                if ($record->type === 'SOA' && ($record->name === $name || str_ends_with('.'.$name, '.'.$record->name))) {
                    return $record->name;
                }
            }

            array_shift($labels);
        }

        return null;
    }

    /**
     * The zone the names of an ending stand in, which publishes who has their DNS: for .co.uk its own, for .co.at the one of
     * .at. Null when nobody could say.
     */
    public function ofEnding(string $ending): ?string
    {
        return str_contains($ending, '.') ? $this->of($ending) : $ending;
    }

    /**
     * The nameservers of a zone, each with the addresses anybody on the internet can reach it at. One that leads into a private
     * network has none: we ask strangers' nameservers here, and never our own neighbours.
     *
     * @return array<string, list<string>> Host => addresses
     */
    public function nameservers(string $zone, int $most = 6): array
    {
        $servers = [];

        foreach (array_slice(HealthContext::hostSet($this->dns->resolve($zone, 'NS')->data('NS', $zone)), 0, $most) as $host) {
            $addresses = [...$this->dns->resolve($host, 'A')->data('A'), ...$this->dns->resolve($host, 'AAAA')->data('AAAA')];
            $servers[$host] = array_values(array_filter($addresses, HealthContext::isPublic(...)));
        }

        return $servers;
    }

    /**
     * Whether the DNS says there is no such name.
     */
    public function isMissing(string $name): bool
    {
        return $this->dns->resolve($name, 'SOA')->status === DnsAnswer::NXDOMAIN;
    }
}
