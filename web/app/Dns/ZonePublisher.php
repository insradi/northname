<?php

namespace App\Dns;

use App\Enums\DnsZoneStatus;
use App\Forwarding\BoxRecords;
use App\Models\DnsZone;
use App\Support\Audit;
use Illuminate\Support\Str;

/**
 * Makes the provider match a zone's records (P41), or deletes a zone that is going. Run by PublishDnsZone after every
 * change, and by `dns:publish` for anything still behind. Publishing is always the whole zone, so running it twice,
 * or late, or after a newer change, does no harm.
 *
 * A failure is kept on the zone for staff (`publish_error`, never shown to customers) and tried again by the next
 * sweep; staff are told when a zone keeps failing, and at once when the provider refuses it for good (another
 * environment's zone, one of Northname's own).
 */
class ZonePublisher
{
    /** A zone that has failed this many sweeps in a row is reported, if its error could pass by itself. */
    private const REPORT_AFTER = 3;

    public function __construct(
        private readonly DnsProviders $providers,
        private readonly DnsZones $zones,
        private readonly DnsAlerts $alerts,
    ) {}

    public function publish(int $zoneId): void
    {
        $zone = DnsZone::query()->find($zoneId);

        if ($zone === null) {
            return;
        }

        try {
            $provider = $this->providers->for($zone->provider);

            if ($zone->status === DnsZoneStatus::Deleting) {
                $provider->deleteZone($zone->name);
                Audit::record('dns.zone_deleted', null, ['domain' => $zone->name], $zone->account_id);
                $zone->delete();

                return;
            }

            // The version is read before the records: a change made meanwhile is published by its own job.
            $version = $zone->version;
            $box = BoxRecords::marker();
            $provider->createZone($zone->name, $this->zones->recordSets($zone));
        } catch (DnsError $error) {
            $this->failed($zone, $error);

            return;
        }

        DnsZone::query()
            ->whereKey($zone->id)
            ->where('published_version', '<', $version)
            ->update(['published_version' => $version, 'published_at' => now()]);

        if ($zone->getAttribute('box_addresses') !== $box) {
            DnsZone::query()->whereKey($zone->id)->update(['box_addresses' => $box, 'published_at' => now()]);
        }

        if ($zone->getAttribute('publish_error') !== null || $zone->getAttribute('publish_failures') > 0) {
            DnsZone::query()->whereKey($zone->id)->update(['publish_error' => null, 'publish_failures' => 0]);
        }
    }

    /**
     * Zones the provider doesn't have up to date, zones on their way out, and zones published while the service box
     * had other addresses, whose forwarded and parked names have to follow it (`dns:publish`).
     *
     * @return list<int>
     */
    public function behind(): array
    {
        $ids = [];

        foreach (DnsZone::query()->where(fn ($query) => $query->whereColumn('published_version', '<', 'version')->orWhere('status', DnsZoneStatus::Deleting->value)->orWhere('box_addresses', '!=', BoxRecords::marker()))->pluck('id') as $id) {
            if (is_int($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function failed(DnsZone $zone, DnsError $error): void
    {
        $failures = (int) $zone->getAttribute('publish_failures') + 1;
        $zone->update(['publish_error' => Str::limit($error->getMessage(), 250), 'publish_failures' => $failures]);

        if ($failures === ($error->retryable ? self::REPORT_AFTER : 1)) {
            Audit::record('dns.publish_failed', null, ['domain' => $zone->name, 'error' => $error->errorCode], $zone->account_id);
            $this->alerts->tellStaff(
                'A DNS zone could not be published',
                sprintf('%s could not be %s: %s', $zone->name, $zone->status === DnsZoneStatus::Deleting ? 'deleted' : 'published', $error->getMessage()),
            );
        }
    }
}
