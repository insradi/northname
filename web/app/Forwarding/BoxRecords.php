<?php

namespace App\Forwarding;

use App\Dns\Data\RecordSet;
use App\Enums\DnsRecordType;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\WebForward;
use App\ServiceBox\ServiceBox;

/**
 * The DNS records that lead forwarded and parked names to the service box (P61). They are worked out each time a zone is
 * published and never stored with the customer's records, so they can't be half removed, and when the box moves to other
 * addresses every zone follows (App\Dns\ZonePublisher::behind).
 */
final class BoxRecords
{
    /**
     * The box's addresses by record type; none while there is no box.
     *
     * @return array<string, list<string>>
     */
    public static function addresses(): array
    {
        $found = [];

        if (ServiceBox::inUse()) {
            foreach (config()->array('northname.service_box.published') as $address) {
                if (is_string($address) && $address !== '') {
                    $found[str_contains($address, ':') ? DnsRecordType::AAAA->value : DnsRecordType::A->value][] = $address;
                }
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * The same as one text, kept with each published zone (`dns_zones.box_addresses`).
     */
    public static function marker(): string
    {
        return implode(' ', array_merge(...array_values(self::addresses())));
    }

    /**
     * The zone's names that lead to the box, and what for (WebHost::FORWARD or WebHost::PARKED).
     *
     * @return array<string, string>
     */
    public static function names(DnsZone $zone): array
    {
        $domain = $zone->domain()->first();

        if (! $domain instanceof Domain || self::addresses() === []) {
            return [];
        }

        $names = array_fill_keys(self::forwarded($zone), WebHost::FORWARD);

        if ($domain->parked_page && array_intersect(WebHosts::PARKED_NAMES, array_keys($names)) === [] && ! self::hasWebsite($zone)) {
            $names += array_fill_keys(WebHosts::PARKED_NAMES, WebHost::PARKED);
        }

        return $names;
    }

    /**
     * The zone's forwarded names, which can't have a website of their own (RecordRules).
     *
     * @return list<string>
     */
    public static function forwarded(DnsZone $zone): array
    {
        $names = [];

        foreach (WebForward::query()->where('domain_id', $zone->getAttribute('domain_id'))->orderBy('name')->pluck('name') as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return list<RecordSet>
     */
    public static function sets(DnsZone $zone): array
    {
        $sets = [];
        $ttl = config()->integer('northname.forwarding.ttl');

        foreach (array_keys(self::names($zone)) as $name) {
            foreach (self::addresses() as $type => $addresses) {
                $sets[] = new RecordSet((string) $name, DnsRecordType::from($type), $ttl, $addresses);
            }
        }

        return $sets;
    }

    private static function hasWebsite(DnsZone $zone): bool
    {
        $records = $zone->records()->getQuery();
        WebHosts::website($records);

        return $records->exists();
    }
}
