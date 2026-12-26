<?php

namespace App\Dns;

use App\Dns\Data\RecordSet;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordInput;
use App\Dns\Records\RecordText;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Enums\DnssecState;
use App\Enums\DnsZoneStatus;
use App\Forwarding\BoxRecords;
use App\Jobs\PublishDnsZone;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Zones on Northname DNS (P41) as the database holds them: making one with the default records, knowing whether a
 * domain uses Northname's nameservers, and the record sets the provider is made to publish. Every change raises the
 * zone's version and queues a PublishDnsZone job once the transaction commits.
 */
class DnsZones
{
    /**
     * Northname's nameservers, without a final dot.
     *
     * @return list<string>
     */
    public static function nameservers(): array
    {
        return array_values(array_map(
            fn (string $host): string => strtolower(rtrim($host, '.')),
            array_filter(config()->array('northname.dns.nameservers'), is_string(...)),
        ));
    }

    /**
     * Whether the registry lists exactly Northname's nameservers for the domain (as it last told us). A mix with other
     * nameservers is not using Northname DNS: those would answer without our records or our signatures.
     */
    public static function usesNorthnameDns(Domain $domain): bool
    {
        $hosts = [];

        foreach ($domain->nameservers()->pluck('hostname') as $hostname) {
            if (is_string($hostname)) {
                $hosts[] = strtolower(rtrim($hostname, '.'));
            }
        }

        $ours = self::nameservers();
        sort($hosts);
        sort($ours);

        return $hosts !== [] && $hosts === $ours;
    }

    /**
     * Northname's own zones, which no account can host (`northname.dns.reserved_zones`).
     */
    public static function reserved(string $name): bool
    {
        foreach (config()->array('northname.dns.reserved_zones') as $reserved) {
            if (is_string($reserved) && ($name === $reserved || str_ends_with($name, '.'.$reserved))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A new zone for the domain, with Northname's nameservers and the default records, queued for publishing.
     */
    public function create(Domain $domain, ?User $user): DnsZone
    {
        return DB::transaction(function () use ($domain, $user): DnsZone {
            $zone = DnsZone::create([
                'account_id' => $domain->account_id,
                'domain_id' => $domain->id,
                'name' => $domain->name,
                'provider' => app(DnsProviders::class)->default(),
                'status' => DnsZoneStatus::Active,
                'version' => 1,
                'published_version' => 0,
                'dnssec' => false,
                'dnssec_state' => DnssecState::Off,
            ]);

            $drafts = [];

            foreach (config()->array('northname.dns.default_records') as $default) {
                if (! is_array($default) || ! is_string($default['name'] ?? null) || ! is_string($default['type'] ?? null) || ! is_string($default['value'] ?? null)) {
                    continue;
                }

                $draft = RecordInput::parse($zone->name, $default['name'], DnsRecordType::from($default['type']), $default['value'], config()->integer('northname.dns.default_ttl'));
                $zone->records()->create(['name' => $draft->name, 'type' => $draft->type, 'ttl' => $draft->ttl, 'content' => $draft->content]);
                $drafts[] = $draft;
            }

            DnsHistory::record($zone, $user, DnsChangeKind::ZoneCreated, [], $drafts);
            Audit::record('dns.zone_created', $user, ['domain' => $domain->name], $domain->account_id);
            $this->queuePublish($zone);

            return $zone;
        });
    }

    /**
     * A domain that has come to use Northname's nameservers without a zone gets one with the default records, so the
     * nameservers answer for it: OVH sets them on new domains, and a customer may type them in by hand. A domain
     * that has a zone, or is one of Northname's own, is left alone.
     */
    public function adopt(Domain $domain): ?DnsZone
    {
        if (! self::usesNorthnameDns($domain) || self::reserved($domain->name) || $domain->dnsZone()->exists()) {
            return null;
        }

        return $this->create($domain, null);
    }

    /**
     * After a change to the zone's records: the provider has to catch up.
     */
    public function changed(DnsZone $zone): void
    {
        $zone->increment('version');
        $this->queuePublish($zone);
    }

    public function queuePublish(DnsZone $zone): void
    {
        PublishDnsZone::dispatch($zone->id)->afterCommit();
    }

    /**
     * DNS publishes the records of one name and type together, with one TTL: the latest one given applies to all.
     */
    public function shareTtl(DnsZone $zone, RecordDraft $draft): void
    {
        $zone->records()->where('name', $draft->name)->where('type', $draft->type->value)->where('ttl', '!=', $draft->ttl)->update(['ttl' => $draft->ttl]);
    }

    /**
     * Where Domain Connect finds Northname's API for a zone (P63): the `_domainconnect` TXT record, the API's
     * address without its scheme. Null while Domain Connect is off.
     */
    public static function domainConnectRecord(): ?string
    {
        if (! config()->boolean('northname.dns.domain_connect.enabled')) {
            return null;
        }

        $api = (string) preg_replace('~^https?://~i', '', rtrim(config()->string('northname.dns.domain_connect.api_url'), '/'));

        return $api === '' ? null : $api;
    }

    /**
     * What the provider publishes for the zone: Northname's NS records and the Domain Connect record, then the
     * customer's records, one set per name and type, and the addresses of forwarded and parked names (P61).
     *
     * @return list<RecordSet>
     */
    public function recordSets(DnsZone $zone): array
    {
        $ttl = config()->integer('northname.dns.default_ttl');
        $sets = [new RecordSet('@', DnsRecordType::NS, $ttl, array_map(
            fn (string $host): string => $host.'.',
            self::nameservers(),
        ))];
        $domainConnect = self::domainConnectRecord();

        if ($domainConnect !== null) {
            $sets[] = new RecordSet('_domainconnect', DnsRecordType::TXT, $ttl, [RecordText::encodeTxt($domainConnect)]);
        }

        /** @var array<string, array{name: string, type: DnsRecordType, ttl: int, contents: list<string>}> $grouped */
        $grouped = [];

        foreach ($zone->records()->orderBy('name')->orderBy('type')->orderBy('id')->get() as $record) {
            $key = $record->name.' '.$record->type->value;
            $grouped[$key] ??= ['name' => $record->name, 'type' => $record->type, 'ttl' => $record->ttl, 'contents' => []];
            // Records of one name and type share a TTL; if they ever differ, the shortest wins.
            $grouped[$key]['ttl'] = min($grouped[$key]['ttl'], $record->ttl);
            $grouped[$key]['contents'][] = $record->content;
        }

        foreach ($grouped as $set) {
            $sets[] = new RecordSet($set['name'], $set['type'], $set['ttl'], $set['contents']);
        }

        return [...$sets, ...BoxRecords::sets($zone)];
    }

    /**
     * A record in its zone's words: "www A 300 192.0.2.1". For the audit log; records are public data.
     */
    public static function describe(DnsRecord $record): string
    {
        return "{$record->name} {$record->type->value} {$record->ttl} {$record->content}";
    }
}
