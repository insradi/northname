<?php

namespace App\Health\Checks;

use App\Enums\HealthSeverity;
use App\Health\Dns\DnsAnswer;
use App\Health\Finding;
use App\Health\HealthContext;

/**
 * Does every nameserver the domain is handed to answer for it, with authority, and do they agree (P64)? Each address
 * is asked for the zone's SOA record directly. An address that answers over IPv4 while its IPv6 one doesn't is a
 * warning, not a failure: most visitors still get through.
 */
final class NameserverCheck implements HealthCheck
{
    public function run(HealthContext $context): array
    {
        if ($context->delegated !== true) {
            return [];
        }

        $findings = [];
        $serials = [];

        foreach ($context->delegation as $host) {
            if (! $context->hasTime()) {
                return [...$findings, Finding::of('nameservers.unknown', HealthSeverity::Unknown)];
            }

            $addresses = $context->glue[$host] ?? $context->addresses($host) ?? [];

            if ($addresses === []) {
                $findings[] = Finding::of('nameservers.no_address', HealthSeverity::Bad, ['host' => $host]);

                continue;
            }

            $answered = false;
            $silentIpv6 = [];

            foreach ($addresses as $address) {
                if (! HealthContext::isPublic($address)) {
                    $findings[] = Finding::of('nameservers.private_address', HealthSeverity::Bad, ['host' => $host, 'address' => $address]);

                    continue;
                }

                $soa = $context->dns->ask($address, $context->name, 'SOA');

                if (! $soa->reached()) {
                    if (str_contains($address, ':')) {
                        $silentIpv6[] = $address;
                    } else {
                        $findings[] = Finding::of('nameservers.unreachable', HealthSeverity::Bad, ['host' => $host, 'address' => $address]);
                    }

                    continue;
                }

                $serial = self::serial($soa, $context->name);

                if ($soa->status !== DnsAnswer::NOERROR || ! $soa->authoritative || $serial === null) {
                    $findings[] = Finding::of('nameservers.lame', HealthSeverity::Bad, ['host' => $host, 'address' => $address, 'status' => $soa->status]);

                    continue;
                }

                $answered = true;
                $serials["{$host} {$address}"] = $serial;
                $context->answering[] = $address;
            }

            foreach ($silentIpv6 as $address) {
                $findings[] = Finding::of('nameservers.unreachable', $answered ? HealthSeverity::Warn : HealthSeverity::Bad, ['host' => $host, 'address' => $address]);
            }
        }

        if (count(array_unique($serials)) > 1) {
            $findings[] = Finding::of('nameservers.out_of_sync', HealthSeverity::Warn, [
                'serials' => array_map(fn (string $where, string $serial): string => "{$where}: {$serial}", array_keys($serials), array_values($serials)),
            ]);
        }

        if ($context->answering !== []) {
            $zone = HealthContext::hostSet($context->dns->ask($context->answering[0], $context->name, 'NS')->data('NS', $context->name));

            if ($zone !== [] && $zone !== $context->delegation) {
                $findings[] = Finding::of('nameservers.zone_differs', HealthSeverity::Warn, ['zone' => $zone, 'delegation' => $context->delegation]);
            }
        }

        return $findings === [] ? [Finding::of('nameservers.ok', HealthSeverity::Ok, ['count' => count($context->delegation)])] : $findings;
    }

    /**
     * The serial of the zone's SOA record in the answer, as a string of digits.
     */
    private static function serial(DnsAnswer $answer, string $name): ?string
    {
        $soa = $answer->data('SOA', $name)[0] ?? null;
        $parts = $soa === null ? [] : (preg_split('/\s+/', trim($soa)) ?: []);

        return isset($parts[2]) && ctype_digit($parts[2]) ? $parts[2] : null;
    }
}
