<?php

namespace App\Dns;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordRules;
use App\Enums\ApiErrorCode;
use App\Enums\DelayedChangeKind;
use App\Enums\DnsChangeKind;
use App\Enums\DnssecState;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Jobs\AdvanceDnssec;
use App\Models\DelayedChange;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Registry\Data\Nameserver;
use App\Registry\Pipeline\OperationQueue;
use App\Security\SecurityProblem;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\DB;

/**
 * What customers do with Northname DNS (P41): host a domain's zone, point the domain at it, edit its records, and
 * switch DNSSEC on or off. Owners and technical members make changes, like every other domain change (P40); everyone
 * in the account sees the zone. Every change is audited, and nothing here waits for the provider: the zone is
 * published by a queued job, and registry work (nameservers, DS records) goes through queued registry operations.
 *
 * Hosting a zone changes nothing at the registry. Pointing the domain here is a nameserver change, so it goes
 * through the change delay when the account has it on (P49). DNSSEC can only be switched on for a domain that uses
 * Northname DNS, and the nameservers can't leave while it is on (DomainActions::setNameservers).
 */
class DnsHosting
{
    public function __construct(
        private readonly DnsZones $zones,
        private readonly DomainActions $actions,
        private readonly OperationQueue $operations,
    ) {}

    /**
     * The domain's zone on Northname DNS, made with the default records if it has none. Nothing changes at the
     * registry: the domain keeps its nameservers until the customer points it here.
     *
     * @throws ClientAreaProblem
     */
    public function host(Domain $domain, User $user): DnsZone
    {
        $this->guard($domain, $user);

        if (DnsZones::reserved($domain->name)) {
            throw new ClientAreaProblem(__('This domain’s DNS can’t be hosted here.'));
        }

        $zone = $domain->dnsZone()->first();

        if ($zone === null) {
            return $this->zones->create($domain, $user);
        }

        if ($zone->status === DnsZoneStatus::Deleting) {
            throw new ClientAreaProblem(__('The zone of :domain is being deleted. Try again in a few minutes.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::ZoneBeingDeleted);
        }

        return $zone;
    }

    /**
     * Points the domain at Northname DNS: its nameservers become the shop's ns1 and ns2 at the registry.
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function delegate(Domain $domain, User $user): RegistryOperation|DelayedChange
    {
        $zone = $this->host($domain, $user);
        $name = LocaleFormat::domain($domain->name);

        if (DnsZones::usesNorthnameDns($domain)) {
            throw new ClientAreaProblem(__(':domain already uses :brand DNS.', ['domain' => $name]));
        }

        // A DS record from the old DNS host would point at a key Northname DNS doesn't have: validating resolvers
        // would stop finding the domain the moment the nameservers change.
        if ($domain->dsRecords()->exists()) {
            throw new ClientAreaProblem(__('The registry still publishes a DS record for :domain from its current DNS host. Remove it in the DNSSEC section of the domain page, wait until that is done, then switch: otherwise the domain stops working for resolvers that check DNSSEC.', ['domain' => $name]));
        }

        if (! $zone->isPublished()) {
            throw new ClientAreaProblem(__('The zone is still being published. Switch the nameservers once it is ready.'));
        }

        Audit::record('dns.delegation_requested', $user, ['domain' => $domain->name], $domain->account_id);

        return $this->actions->setNameservers($domain, $user, array_map(fn (string $host): Nameserver => new Nameserver($host), DnsZones::nameservers()));
    }

    /**
     * @throws ClientAreaProblem
     */
    public function addRecord(DnsZone $zone, User $user, RecordDraft $draft): DnsRecord
    {
        $this->guardZone($zone, $user);

        return DB::transaction(function () use ($zone, $user, $draft): DnsRecord {
            $locked = DnsZone::query()->lockForUpdate()->findOrFail($zone->id);
            RecordRules::check($locked, $draft);
            [$siblingsBefore, $siblingsAfter] = $this->ttlSiblings($locked, $draft);

            $record = $locked->records()->create(['name' => $draft->name, 'type' => $draft->type, 'ttl' => $draft->ttl, 'content' => $draft->content]);
            $this->zones->shareTtl($locked, $draft);
            $this->zones->changed($locked);

            DnsHistory::record($locked, $user, DnsChangeKind::RecordAdded, $siblingsBefore, [$draft, ...$siblingsAfter]);
            Audit::record('dns.record_added', $user, ['domain' => $locked->name, 'record' => DnsZones::describe($record)], $locked->account_id);

            return $record;
        });
    }

    /**
     * @throws ClientAreaProblem
     */
    public function updateRecord(DnsRecord $record, User $user, RecordDraft $draft): DnsRecord
    {
        $zone = $record->zone()->firstOrFail();
        $this->guardZone($zone, $user);

        return DB::transaction(function () use ($zone, $record, $user, $draft): DnsRecord {
            $locked = DnsZone::query()->lockForUpdate()->findOrFail($zone->id);
            $before = DnsZones::describe($record);
            $old = RecordDraft::fromRecord($record);
            RecordRules::check($locked, $draft, $record);
            [$siblingsBefore, $siblingsAfter] = $this->ttlSiblings($locked, $draft, $record->id);

            $record->update(['name' => $draft->name, 'type' => $draft->type, 'ttl' => $draft->ttl, 'content' => $draft->content]);
            $this->zones->shareTtl($locked, $draft);
            $this->zones->changed($locked);

            DnsHistory::record($locked, $user, DnsChangeKind::RecordChanged, [$old, ...$siblingsBefore], [$draft, ...$siblingsAfter]);
            Audit::record('dns.record_changed', $user, ['domain' => $locked->name, 'from' => $before, 'to' => DnsZones::describe($record)], $locked->account_id);

            return $record;
        });
    }

    /**
     * @throws ClientAreaProblem
     */
    public function deleteRecord(DnsRecord $record, User $user): void
    {
        $zone = $record->zone()->firstOrFail();
        $this->guardZone($zone, $user);

        DB::transaction(function () use ($zone, $record, $user): void {
            $locked = DnsZone::query()->lockForUpdate()->findOrFail($zone->id);
            $record->delete();
            $this->zones->changed($locked);

            DnsHistory::record($locked, $user, DnsChangeKind::RecordRemoved, [RecordDraft::fromRecord($record)], []);
            Audit::record('dns.record_removed', $user, ['domain' => $locked->name, 'record' => DnsZones::describe($record)], $locked->account_id);
        });
    }

    /**
     * Starts switching DNSSEC on: the zone is signed, and its DS record goes to the registry once ns1 and ns2 serve
     * the key (App\Dns\DnssecProgress). Also a second try after the registry refused the DS record.
     *
     * @throws ClientAreaProblem
     */
    public function turnOnDnssec(DnsZone $zone, User $user): void
    {
        $domain = $this->guardZone($zone, $user);
        $name = LocaleFormat::domain($domain->name);

        if (! $domain->tld()->firstOrFail()->supports_dnssec) {
            throw new ClientAreaProblem(__('DNSSEC is not available for this ending.'), ApiErrorCode::DnssecNotSupported);
        }

        if (! in_array($zone->dnssec_state, [DnssecState::Off, DnssecState::Failed], true)) {
            throw new ClientAreaProblem(__('DNSSEC is already on for :domain, or on its way.', ['domain' => $name]), ApiErrorCode::NothingToChange);
        }

        if (! DnsZones::usesNorthnameDns($domain)) {
            throw new ClientAreaProblem(__('Point :domain at :brand DNS first. DNSSEC can be switched on once the registry lists our nameservers.', ['domain' => $name]));
        }

        if ($this->actions->pending($domain, [RegistryOperationType::SetNameservers, RegistryOperationType::AddDs, RegistryOperationType::RemoveDs])
            || $this->actions->waitingForOwners($domain, [DelayedChangeKind::Nameservers])) {
            throw new ClientAreaProblem(__('A change to :domain is still on its way to the registry. Wait until it is done.', ['domain' => $name]), ApiErrorCode::ChangePending);
        }

        if ($domain->dsRecords()->exists()) {
            throw new ClientAreaProblem(__('The registry still publishes another DS record for :domain. Remove it in the DNSSEC section of the domain page first.', ['domain' => $name]));
        }

        $zone->update(['dnssec_state' => DnssecState::Signing, 'dnssec_since' => now(), 'dnssec_problem' => null, 'dnssec_alerted_at' => null]);
        Audit::record('dns.dnssec_on_requested', $user, ['domain' => $domain->name], $domain->account_id);

        AdvanceDnssec::dispatch($zone->id)->afterCommit();
    }

    /**
     * Starts switching DNSSEC off: the DS record leaves the registry first, and the zone is unsigned only once
     * resolvers have had time to forget it.
     *
     * @throws ClientAreaProblem
     */
    public function turnOffDnssec(DnsZone $zone, User $user): void
    {
        $domain = $this->guardZone($zone, $user);
        $name = LocaleFormat::domain($domain->name);

        if ($zone->dnssec_state === DnssecState::Off || $zone->dnssec_state === DnssecState::Unpublishing) {
            throw new ClientAreaProblem(__('DNSSEC is already off for :domain, or on its way off.', ['domain' => $name]), ApiErrorCode::NothingToChange);
        }

        if ($zone->dnssec_state === DnssecState::Publishing) {
            throw new ClientAreaProblem(__('The DS record of :domain is on its way to the registry. Switch DNSSEC off once it has arrived.', ['domain' => $name]), ApiErrorCode::ChangePending);
        }

        $operation = null;
        $key = $zone->key();

        // Only a DS record that was ever sent needs removing: after Signing nothing was.
        if ($zone->getAttribute('ds_operation_id') !== null && $key !== null) {
            $since = now();
            $operation = $this->operations->queue(
                $domain->tld()->firstOrFail()->backend,
                RegistryOperationType::RemoveDs,
                $key->ds->toRequest(),
                $domain,
                null,
                'dns_zone:'.$zone->id.':ds_remove:'.$since->timestamp,
            );
        }

        $zone->update([
            'dnssec_state' => DnssecState::Unpublishing,
            'dnssec_since' => now(),
            'ds_operation_id' => $operation?->id,
            'dnssec_problem' => null,
            'dnssec_alerted_at' => null,
        ]);
        Audit::record('dns.dnssec_off_requested', $user, ['domain' => $domain->name], $domain->account_id);

        AdvanceDnssec::dispatch($zone->id)->afterCommit();
    }

    /**
     * Deletes the zone from Northname DNS. Only once the domain no longer uses it (or has left), and DNSSEC is off.
     *
     * @throws ClientAreaProblem
     */
    public function deleteZone(DnsZone $zone, User $user): void
    {
        $domain = $zone->domain()->first();

        if (! $domain instanceof Domain || $user->roleIn($domain->account()->firstOrFail())?->managesDomains() !== true) {
            throw new ClientAreaProblem(__('Only the account’s owners and technical members can do this.'), ApiErrorCode::RoleForbidden);
        }

        $name = LocaleFormat::domain($domain->name);

        if ($domain->status === DomainStatus::Active && DnsZones::usesNorthnameDns($domain)) {
            throw new ClientAreaProblem(__(':domain still uses :brand DNS. Point it at other nameservers first, or its website and email stop working.', ['domain' => $name]), ApiErrorCode::ZoneInUse);
        }

        if ($this->actions->pending($domain, [RegistryOperationType::SetNameservers]) || $this->actions->waitingForOwners($domain, [DelayedChangeKind::Nameservers])) {
            throw new ClientAreaProblem(__('A nameserver change for :domain is still on its way. Wait until it is done.', ['domain' => $name]), ApiErrorCode::ZoneInUse);
        }

        if ($zone->dnssec_state !== DnssecState::Off && $zone->dnssec_state !== DnssecState::Failed) {
            throw new ClientAreaProblem(__('Switch DNSSEC off, and wait until it is off, before deleting the zone.'), ApiErrorCode::ZoneInUse);
        }

        $zone->update(['status' => DnsZoneStatus::Deleting]);
        Audit::record('dns.zone_delete_requested', $user, ['domain' => $domain->name], $domain->account_id);
        $this->zones->queuePublish($zone);
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guard(Domain $domain, User $user): void
    {
        ZoneAccess::domain($domain, $user);
    }

    /**
     * The zone's domain, when $user may change the zone now (ZoneAccess). Templates (P63) change zones under the same
     * rule.
     *
     * @throws ClientAreaProblem
     */
    public function guardZone(DnsZone $zone, User $user): Domain
    {
        return ZoneAccess::zone($zone, $user);
    }

    /**
     * The other records of $draft's name and type whose TTL the change makes the same as its own (DNS gives a set one
     * TTL): as they were, and as they will be. The history keeps both, so an undo puts the old TTLs back.
     *
     * @return array{0: list<RecordDraft>, 1: list<RecordDraft>}
     */
    private function ttlSiblings(DnsZone $zone, RecordDraft $draft, ?int $except = null): array
    {
        $before = [];
        $after = [];

        foreach ($zone->records()->where('name', $draft->name)->where('type', $draft->type->value)->where('ttl', '!=', $draft->ttl)->get() as $sibling) {
            if ($sibling->id !== $except) {
                $old = RecordDraft::fromRecord($sibling);
                $before[] = $old;
                $after[] = new RecordDraft($old->name, $old->type, $draft->ttl, $old->content);
            }
        }

        return [$before, $after];
    }
}
