<?php

namespace App\Dns;

use App\Enums\DnssecState;
use App\Enums\DnsZoneStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Registry\Pipeline\OperationQueue;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Moves DNSSEC along for zones on Northname DNS (P41), one safe step at a time (`dns:dnssec` every five minutes, and
 * at once after a customer's click). The order is what keeps a domain resolving for validating resolvers:
 *
 * - on: sign the zone; wait until ns1 and ns2 both serve its key and `publish_after_minutes` have passed; only then
 *   send the DS record to the registry (a queued registry operation, with the key itself for registries that take
 *   keys); DNSSEC is on once the registry has it;
 * - off: remove the DS record at the registry first; wait `unsign_after_hours` for resolvers to forget it; only then
 *   unsign the zone.
 *
 * A registry that refuses the DS record leaves the zone signed without one, which does no harm; the customer can try
 * again. A registry that doesn't remove it leaves the zone signed, and staff are told.
 */
class DnssecProgress
{
    public function __construct(
        private readonly DnsProviders $providers,
        private readonly NameserverProbe $probe,
        private readonly OperationQueue $operations,
        private readonly DnsAlerts $alerts,
    ) {}

    /**
     * Every zone with DNSSEC on its way on or off.
     */
    public function run(): int
    {
        $zones = DnsZone::query()
            ->where('status', DnsZoneStatus::Active->value)
            ->whereIn('dnssec_state', [DnssecState::Signing->value, DnssecState::Publishing->value, DnssecState::Unpublishing->value])
            ->pluck('id');

        foreach ($zones as $id) {
            if (is_int($id)) {
                $this->advance($id);
            }
        }

        return $zones->count();
    }

    public function advance(int $zoneId): void
    {
        // One step at a time per zone, whether the schedule or a click got here first.
        Cache::lock('dnssec-zone-'.$zoneId, 120)->get(function () use ($zoneId): void {
            $zone = DnsZone::query()->find($zoneId);

            if ($zone === null || $zone->status !== DnsZoneStatus::Active) {
                return;
            }

            try {
                if ($zone->dnssec_state === DnssecState::Signing) {
                    $this->sign($zone);
                } elseif ($zone->dnssec_state === DnssecState::Publishing) {
                    $this->publishing($zone);
                } elseif ($zone->dnssec_state === DnssecState::Unpublishing) {
                    $this->unpublishing($zone);
                }
            } catch (DnsError $error) {
                // The provider will be asked again on the next run; staff hear if it goes on.
                $this->stuck($zone, $error->getMessage());
            }
        });
    }

    private function sign(DnsZone $zone): void
    {
        $domain = $zone->domain()->first();

        if (! $domain instanceof Domain) {
            return;
        }

        $key = $zone->key();

        if (! $zone->getAttribute('dnssec') || $key === null) {
            $key = $this->providers->for($zone->provider)->sign($zone->name);
            $zone->update(['dnssec' => true, 'dnssec_signed_at' => now(), 'dnssec_key' => $key->toArray()]);
            Audit::record('dns.zone_signed', null, ['domain' => $zone->name, 'key_tag' => $key->ds->keyTag], $zone->account_id);
        }

        $signedAt = $zone->getAttribute('dnssec_signed_at');

        if ($signedAt instanceof CarbonInterface && $signedAt->greaterThan(now()->subMinutes(config()->integer('northname.dns.dnssec.publish_after_minutes')))) {
            return;
        }

        if (! $this->probe->servesKey($zone->name, $key->dnskey)) {
            $this->stuck($zone, 'ns1 and ns2 do not serve the zone\'s key yet.');

            return;
        }

        // The nameservers may have been moved away meanwhile: then the DS record would point at a key nobody serves.
        if (! DnsZones::usesNorthnameDns($domain)) {
            $zone->update(['dnssec_state' => DnssecState::Failed, 'dnssec_problem' => DnsZone::PROBLEM_NOT_DELEGATED, 'dnssec_since' => now()]);

            return;
        }

        $since = $zone->getAttribute('dnssec_since');
        $operation = $this->operations->queue(
            $domain->tld()->firstOrFail()->backend,
            RegistryOperationType::AddDs,
            $key->ds->toRequest(),
            $domain,
            null,
            'dns_zone:'.$zone->id.':ds_add:'.($since instanceof CarbonInterface ? $since->timestamp : 0),
        );

        $zone->update(['dnssec_state' => DnssecState::Publishing, 'ds_operation_id' => $operation->id, 'dnssec_alerted_at' => null]);
    }

    private function publishing(DnsZone $zone): void
    {
        $operation = $zone->dsOperation()->first();

        if ($operation === null) {
            $zone->update(['dnssec_state' => DnssecState::Signing]);

            return;
        }

        if ($operation->status === RegistryOperationStatus::Succeeded) {
            $zone->update(['dnssec_state' => DnssecState::On, 'dnssec_since' => now(), 'dnssec_problem' => null, 'dnssec_alerted_at' => null]);
            Audit::record('dns.dnssec_on', null, ['domain' => $zone->name], $zone->account_id);

            return;
        }

        if (in_array($operation->status, [RegistryOperationStatus::Failed, RegistryOperationStatus::Cancelled], true)) {
            $zone->update(['dnssec_state' => DnssecState::Failed, 'dnssec_problem' => DnsZone::PROBLEM_PUBLISH_FAILED, 'dnssec_since' => now()]);
            $this->alerts->tellStaff(
                'A DS record was not published',
                sprintf('The registry did not take the DS record for %s (operation %s). The zone stays signed without it; the customer can try again.', $zone->name, $operation->uuid),
            );

            return;
        }

        $this->stuck($zone, 'The DS record has been on its way to the registry for a long time.');
    }

    private function unpublishing(DnsZone $zone): void
    {
        $operation = $zone->dsOperation()->first();

        // No DS record was ever sent in this round, so there is nothing for resolvers to forget.
        if ($operation === null || $operation->type !== RegistryOperationType::RemoveDs) {
            $this->unsign($zone);

            return;
        }

        if (in_array($operation->status, [RegistryOperationStatus::Failed, RegistryOperationStatus::Cancelled], true)) {
            $zone->update(['dnssec_state' => DnssecState::On, 'dnssec_problem' => DnsZone::PROBLEM_REMOVE_FAILED, 'dnssec_since' => now()]);
            $this->alerts->tellStaff(
                'A DS record was not removed',
                sprintf('The registry did not remove the DS record of %s (operation %s), so the zone stays signed. Remove it at the registry before anything else changes.', $zone->name, $operation->uuid),
            );

            return;
        }

        $finished = $operation->getAttribute('finished_at');

        if ($operation->status !== RegistryOperationStatus::Succeeded || ! $finished instanceof CarbonInterface) {
            $this->stuck($zone, 'Removing the DS record at the registry is taking a long time.');

            return;
        }

        if ($finished->greaterThan(now()->subHours(config()->integer('northname.dns.dnssec.unsign_after_hours')))) {
            return;
        }

        $this->unsign($zone);
    }

    private function unsign(DnsZone $zone): void
    {
        $this->providers->for($zone->provider)->unsign($zone->name);

        $zone->update([
            'dnssec' => false,
            'dnssec_state' => DnssecState::Off,
            'dnssec_since' => now(),
            'dnssec_signed_at' => null,
            'dnssec_key' => null,
            'ds_operation_id' => null,
            'dnssec_problem' => null,
            'dnssec_alerted_at' => null,
        ]);

        Audit::record('dns.dnssec_off', null, ['domain' => $zone->name], $zone->account_id);
    }

    /**
     * Nothing to do yet. If it has been like this for `stuck_after_hours`, staff are told once.
     */
    private function stuck(DnsZone $zone, string $why): void
    {
        $since = $zone->getAttribute('dnssec_since');

        if ($zone->getAttribute('dnssec_alerted_at') !== null
            || ! $since instanceof CarbonInterface
            || $since->greaterThan(now()->subHours(config()->integer('northname.dns.dnssec.stuck_after_hours')))) {
            return;
        }

        $zone->update(['dnssec_alerted_at' => now()]);
        $this->alerts->tellStaff('DNSSEC is stuck for a zone', sprintf('%s (%s): %s', $zone->name, $zone->dnssec_state->value, $why));
    }
}
