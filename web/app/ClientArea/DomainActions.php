<?php

namespace App\ClientArea;

use App\Dns\DnsZones;
use App\Enums\AccountRole;
use App\Enums\ApiErrorCode;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\DnssecState;
use App\Enums\DomainStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\BulkRun;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\DomainDsRecord;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\User;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use App\Registry\Pipeline\OperationQueue;
use App\Security\ChangeDelay;
use App\Security\SecurityAlerts;
use App\Security\SecurityProblem;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use App\Whois\PrivacyTexts;
use App\Whois\WhoisPrivacy;
use SensitiveParameter;

/**
 * What customers change on their own domains in the client area (P40). Every change is a registry operation queued
 * like any other (OperationQueue), never run inside the request: the domain page shows it as on its way until the
 * registry has done it. Each action checks the member's role, that the domain can be changed at all and that the
 * same kind of change isn't already on its way, and is audited.
 *
 * Owners and technical members change nameservers, DNSSEC, the transfer lock and transfer codes; owners and billing
 * members switch automatic renewal. A frozen account (P32) keeps its domains locked and gets no transfer codes.
 *
 * Hijack protection (P49): in an account with the change delay on, new nameservers, a transfer code and unlocking
 * wait for the owners (App\Security\ChangeDelay) and these methods return the held change instead of an operation.
 * Showing a transfer code alerts the owners and technical members.
 *
 * Northname DNS (P41): while a zone's DNSSEC depends on Northname's nameservers they can't be changed, and the DS
 * record of such a zone is published and removed by App\Dns\DnssecProgress, never typed in here.
 *
 * Many domains at once (P66, App\Portfolio\BulkRuns) go through the same methods. The run has then waited for the owners,
 * and alerted them, as a whole, so the single change does neither.
 */
class DomainActions
{
    /** Registry work that isn't finished: queued, running, retrying, waiting for a person or parked for staff. */
    public const OPEN = [
        RegistryOperationStatus::Queued,
        RegistryOperationStatus::Running,
        RegistryOperationStatus::Retrying,
        RegistryOperationStatus::Waiting,
        RegistryOperationStatus::NeedsHuman,
    ];

    public function __construct(
        private readonly OperationQueue $operations,
        private readonly IdentityCheck $identity,
        private readonly ChangeDelay $delay,
        private readonly SecurityAlerts $alerts,
    ) {}

    /**
     * @param  list<Nameserver>  $nameservers
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function setNameservers(Domain $domain, User $user, array $nameservers, ?BulkRun $bulk = null): RegistryOperation|DelayedChange
    {
        $this->guardTechnical($domain, $user, [RegistryOperationType::SetNameservers]);

        if ($this->hasNameservers($domain, $nameservers)) {
            throw new ClientAreaProblem(__('Those are already the nameservers of :domain.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::NothingToChange);
        }

        // A DS record for the zone on Northname DNS is at the registry, or on its way: other nameservers wouldn't serve
        // the key it points at, and validating resolvers would stop finding the domain (P41).
        $zone = $domain->dnsZone()->first();
        $hosts = array_map(fn (Nameserver $nameserver): string => $nameserver->hostname, $nameservers);
        sort($hosts);
        $ours = DnsZones::nameservers();
        sort($ours);

        if ($zone !== null && $zone->dnssec_state->needsOurNameservers() && $hosts !== $ours) {
            throw new ClientAreaProblem(__('DNSSEC is on for :domain at :brand DNS. Switch it off on the DNS page first, and change the nameservers once it is off.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::DnssecInUse);
        }

        $this->audit('domain.nameservers_requested', $domain, $user, [
            'nameservers' => array_map(fn (Nameserver $nameserver): string => $nameserver->hostname, $nameservers),
        ]);

        $request = ['nameservers' => array_map(fn (Nameserver $nameserver): array => $nameserver->toArray(), $nameservers)]
            + ($bulk === null ? [] : ['bulk' => $bulk->uuid]);
        $account = $this->account($domain);

        if ($bulk === null && $this->delay->applies($account)) {
            return $this->delay->hold($account, $domain, $user, DelayedChangeKind::Nameservers, $request);
        }

        return $this->operations->queue($this->tld($domain)->backend, RegistryOperationType::SetNameservers, $request, $domain);
    }

    /**
     * Whether these are the domain's nameservers already, in this order.
     *
     * @param  list<Nameserver>  $nameservers
     */
    public function hasNameservers(Domain $domain, array $nameservers): bool
    {
        return $this->signature($nameservers) === $this->currentSignature($domain);
    }

    /**
     * @throws ClientAreaProblem
     */
    public function addDs(Domain $domain, User $user, DsData $ds): RegistryOperation
    {
        $this->guardTechnical($domain, $user, [RegistryOperationType::AddDs, RegistryOperationType::RemoveDs]);
        $tld = $this->tld($domain);

        if (! $tld->supports_dnssec) {
            throw new ClientAreaProblem(__('DNSSEC is not available for this ending.'), ApiErrorCode::DnssecNotSupported);
        }

        // Northname DNS publishes the DS record of its own zones by itself (P41): one typed here would point at a key
        // the zone doesn't have.
        if ($domain->dnsZone()->exists() && DnsZones::usesNorthnameDns($domain)) {
            throw new ClientAreaProblem(__(':domain uses :brand DNS, which publishes its DS record by itself. Switch DNSSEC on or off on the DNS page.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::DnssecManagedByZone);
        }

        $records = $domain->dsRecords()->get();

        foreach ($records as $record) {
            if ($this->ds($record)->equals($ds)) {
                throw new ClientAreaProblem(__('That DS record is already published.'), ApiErrorCode::NothingToChange);
            }
        }

        // Dynadot keeps one DS record per domain (P22): a second would replace the first without a word.
        if ($tld->backend === RegistryBackend::Dynadot && $records->isNotEmpty()) {
            throw new ClientAreaProblem(__('This ending keeps one DS record per domain. Remove the current one first.'), ApiErrorCode::TooManyDsRecords);
        }

        $this->audit('domain.ds_add_requested', $domain, $user, ['key_tag' => $ds->keyTag, 'algorithm' => $ds->algorithm]);

        return $this->operations->queue($tld->backend, RegistryOperationType::AddDs, ['ds' => $ds->toArray()], $domain);
    }

    /**
     * @throws ClientAreaProblem
     */
    public function removeDs(Domain $domain, User $user, DomainDsRecord $record): RegistryOperation
    {
        $this->guardTechnical($domain, $user, [RegistryOperationType::AddDs, RegistryOperationType::RemoveDs]);

        if ($record->domain_id !== $domain->id) {
            throw new ClientAreaProblem(__('That DS record is not published for :domain.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::NotFound);
        }

        // The DS record of a zone on Northname DNS goes when DNSSEC is switched off there, in the right order (P41).
        $zone = $domain->dnsZone()->first();
        $key = $zone?->key();

        if ($zone !== null && $key !== null && $zone->dnssec_state !== DnssecState::Off && $key->ds->equals($this->ds($record))) {
            throw new ClientAreaProblem(__('This DS record belongs to :brand DNS. Switch DNSSEC off on the DNS page instead.'), ApiErrorCode::DnssecManagedByZone);
        }

        $this->audit('domain.ds_remove_requested', $domain, $user, ['key_tag' => $record->key_tag, 'algorithm' => $record->algorithm]);

        return $this->operations->queue($this->tld($domain)->backend, RegistryOperationType::RemoveDs, ['ds' => $this->ds($record)->toArray()], $domain);
    }

    /**
     * Locks or unlocks transfers away. A .fi domain has no lock of its own: it moves only with a transfer key, so
     * "locking" it removes the key and there is nothing to unlock (a new key is asked for instead). Locking is never
     * delayed; unlocking waits for the owners when the account's change delay is on.
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function setLock(Domain $domain, User $user, bool $locked, ?BulkRun $bulk = null): RegistryOperation|DelayedChange
    {
        $this->guardTechnical($domain, $user, [RegistryOperationType::SetLock, RegistryOperationType::AuthCode]);
        $backend = $this->tld($domain)->backend;

        if (! $locked && $this->account($domain)->isFrozen()) {
            throw new ClientAreaProblem(__('This account is frozen, so its domains stay locked. Contact us to sort it out.'), ApiErrorCode::AccountFrozen);
        }

        if (! $locked && $backend === RegistryBackend::FiEpp) {
            throw new ClientAreaProblem(__('A .fi domain has no separate lock. Ask for a transfer key instead.'), ApiErrorCode::LockNotSupported);
        }

        if ($backend !== RegistryBackend::FiEpp && $domain->transfer_lock === $locked) {
            throw new ClientAreaProblem($locked
                ? __(':domain is already locked.', ['domain' => LocaleFormat::domain($domain->name)])
                : __(':domain is already unlocked.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::NothingToChange);
        }

        $this->audit('domain.lock_requested', $domain, $user, ['locked' => $locked]);

        $account = $this->account($domain);

        if (! $locked && $bulk === null && $this->delay->applies($account)) {
            return $this->delay->hold($account, $domain, $user, DelayedChangeKind::Unlock);
        }

        return $this->operations->queue($backend, RegistryOperationType::SetLock, ['locked' => $locked], $domain);
    }

    /**
     * Keeps the holder out of the public record (P67), or shows them there. Hiding is for owners and technical members, like
     * other changes. What has been public can't be called back, so only an owner can show the holder, and only by saying
     * that the holder agrees.
     *
     * @throws ClientAreaProblem
     */
    public function setPrivacy(Domain $domain, User $user, bool $hidden, bool $holderAgrees = false): RegistryOperation
    {
        $tld = $this->tld($domain);

        if (! WhoisPrivacy::offered($tld)) {
            throw new ClientAreaProblem(PrivacyTexts::noSwitch($tld), ApiErrorCode::PrivacyNotSupported);
        }

        // A new holder on the way isn't the one the customer is deciding for.
        $this->guardTechnical($domain, $user, [RegistryOperationType::SetPrivacy, RegistryOperationType::ChangeHolder]);

        if ($domain->whois_privacy === $hidden) {
            throw new ClientAreaProblem($hidden ? __('The holder’s details are hidden already.') : __('The holder’s details are public already.'), ApiErrorCode::NothingToChange);
        }

        if (! $hidden && $user->roleIn($this->account($domain)) !== AccountRole::Owner) {
            throw new ClientAreaProblem(__('Only the account’s owners can make the holder’s details public.'), ApiErrorCode::RoleForbidden);
        }

        if (! $hidden && ! $holderAgrees) {
            throw new ClientAreaProblem(__('Tick the box first: the holder has to agree.'), ApiErrorCode::HolderConsentRequired);
        }

        $this->audit('domain.privacy_requested', $domain, $user, ['hidden' => $hidden] + ($hidden ? [] : ['holder_agrees' => true]));

        return $this->operations->queue($tld->backend, RegistryOperationType::SetPrivacy, ['hidden' => $hidden], $domain);
    }

    /**
     * Asks the registry for a transfer code (for .fi a new transfer key, which replaces any earlier one). The code is
     * stored encrypted on the domain and shown only after the customer confirms who they are.
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function requestTransferCode(Domain $domain, User $user): RegistryOperation|DelayedChange
    {
        $this->guardTechnical($domain, $user, [RegistryOperationType::AuthCode, RegistryOperationType::SetLock]);
        $account = $this->account($domain);

        if ($account->isFrozen()) {
            throw new ClientAreaProblem(__('This account is frozen, so no transfer codes are given. Contact us to sort it out.'), ApiErrorCode::AccountFrozen);
        }

        $this->audit('domain.auth_code_requested', $domain, $user);

        if ($this->delay->applies($account)) {
            return $this->delay->hold($account, $domain, $user, DelayedChangeKind::TransferCode);
        }

        return $this->operations->queue($this->tld($domain)->backend, RegistryOperationType::AuthCode, [], $domain);
    }

    public function transferCode(Domain $domain): TransferCodeState
    {
        $request = $domain->registryOperations()->where('type', RegistryOperationType::AuthCode->value)->latest('id')->first();

        if ($request === null) {
            return new TransferCodeState(TransferCodeState::NONE);
        }

        if (in_array($request->status, self::OPEN, true)) {
            return new TransferCodeState(TransferCodeState::PENDING);
        }

        if ($request->status !== RegistryOperationStatus::Succeeded) {
            return new TransferCodeState(TransferCodeState::FAILED);
        }

        $lockedSince = $domain->registryOperations()
            ->where('type', RegistryOperationType::SetLock->value)
            ->where('status', RegistryOperationStatus::Succeeded->value)
            ->where('id', '>', $request->id)
            ->get()
            ->contains(fn (RegistryOperation $lock): bool => ($lock->getAttribute('request')['locked'] ?? null) === true);

        if ($lockedSince || blank($domain->getAttribute('auth_code'))) {
            return new TransferCodeState(TransferCodeState::NONE);
        }

        return new TransferCodeState(TransferCodeState::READY, $request->getAttribute('finished_at'));
    }

    /**
     * The transfer code, once the customer has typed their password again (and their authenticator code, if they
     * use one). Every showing is audited, and the owners and technical members are alerted (P49).
     *
     * @throws ClientAreaProblem
     */
    public function revealTransferCode(Domain $domain, User $user, #[SensitiveParameter] string $password, ?string $code, ?string $ip = null): string
    {
        $this->guardTransferCode($domain, $user);
        $this->identity->verify($user, $password, $code);

        return $this->handOverTransferCode($domain, $user, $ip, null);
    }

    /**
     * The transfer code for a program (P74). Nobody types a password there, but whoever made the token did, and gave it the scope
     * for exactly this. Audited and told to the owners like any other showing.
     *
     * @throws ClientAreaProblem
     */
    public function transferCodeForToken(Domain $domain, User $user, ApiToken $token, ?string $ip): string
    {
        $this->guardTransferCode($domain, $user);

        return $this->handOverTransferCode($domain, $user, $ip, $token);
    }

    /**
     * Changes of these kinds still waiting for the owners of an account with the change delay on (P49).
     *
     * @param  list<DelayedChangeKind>  $kinds
     */
    public function waitingForOwners(Domain $domain, array $kinds): bool
    {
        return $domain->delayedChanges()
            ->where('status', DelayedChangeStatus::Waiting->value)
            ->whereIn('kind', array_map(fn (DelayedChangeKind $kind): string => $kind->value, $kinds))
            ->exists();
    }

    /**
     * Automatic renewal is the customer's standing instruction; renewing on it is P42's job.
     *
     * @throws ClientAreaProblem
     */
    public function setAutoRenew(Domain $domain, User $user, bool $on): void
    {
        $role = $user->roleIn($this->account($domain));

        if ($role === null || ! $role->managesMoney()) {
            throw new ClientAreaProblem(__('Only the account’s owners and billing members can do this.'), ApiErrorCode::RoleForbidden);
        }

        if ($domain->auto_renew === $on) {
            return;
        }

        $domain->update(['auto_renew' => $on]);
        $this->audit('domain.auto_renew_changed', $domain, $user, ['auto_renew' => $on]);
    }

    /**
     * Whether a change of one of these kinds is still on its way for the domain.
     *
     * @param  list<RegistryOperationType>  $kinds
     */
    public function pending(Domain $domain, array $kinds): bool
    {
        return $domain->registryOperations()
            ->whereIn('type', array_map(fn (RegistryOperationType $kind): string => $kind->value, $kinds))
            ->whereIn('status', array_map(fn (RegistryOperationStatus $status): string => $status->value, self::OPEN))
            ->exists();
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guardTransferCode(Domain $domain, User $user): void
    {
        if ($user->roleIn($this->account($domain))?->managesDomains() !== true) {
            throw new ClientAreaProblem(__('Only the account’s owners and technical members can do this.'), ApiErrorCode::RoleForbidden);
        }

        if ($this->account($domain)->isFrozen()) {
            throw new ClientAreaProblem(__('This account is frozen, so no transfer codes are given. Contact us to sort it out.'), ApiErrorCode::AccountFrozen);
        }

        if ($domain->isSuspended()) {
            throw new ClientAreaProblem(self::suspendedMessage($domain), ApiErrorCode::DomainSuspended);
        }
    }

    /**
     * @throws ClientAreaProblem
     */
    private function handOverTransferCode(Domain $domain, User $user, ?string $ip, ?ApiToken $token): string
    {
        $code = $domain->getAttribute('auth_code');

        if (! $this->transferCode($domain)->isReady() || ! is_string($code) || $code === '') {
            throw new ClientAreaProblem(__('Ask for a transfer code first.'), ApiErrorCode::TransferKeyNotReady);
        }

        $this->audit('domain.auth_code_shown', $domain, $user);
        $this->alerts->transferCodeShown($domain, $user, $ip, $token?->name);

        return $code;
    }

    /**
     * Why a domain suspended for abuse (P48) can't be changed.
     */
    public static function suspendedMessage(Domain $domain): string
    {
        return __(':domain is suspended because of a report of abuse, so it can’t be changed or moved. Contact us to resolve it.', ['domain' => LocaleFormat::domain($domain->name)]);
    }

    /**
     * @param  list<RegistryOperationType>  $kinds  Changes that must not be on their way at the same time
     *
     * @throws ClientAreaProblem
     */
    private function guardTechnical(Domain $domain, User $user, array $kinds): void
    {
        $role = $user->roleIn($this->account($domain));

        if (! $role instanceof AccountRole || ! $role->managesDomains()) {
            throw new ClientAreaProblem(__('Only the account’s owners and technical members can do this.'), ApiErrorCode::RoleForbidden);
        }

        if ($domain->status !== DomainStatus::Active) {
            throw new ClientAreaProblem(__(':domain can’t be changed while it is not active.', ['domain' => LocaleFormat::domain($domain->name)]), ApiErrorCode::DomainNotActive);
        }

        // Suspended for abuse (P48): nothing changes, so it can't be moved out of reach meanwhile.
        if ($domain->isSuspended()) {
            throw new ClientAreaProblem(self::suspendedMessage($domain), ApiErrorCode::DomainSuspended);
        }

        if ($this->pending($domain, $kinds)) {
            throw new ClientAreaProblem(__('A change like this is already on its way to the registry. Wait until it is done.'), ApiErrorCode::ChangePending);
        }
    }

    /**
     * @param  list<Nameserver>  $nameservers
     */
    private function signature(array $nameservers): string
    {
        return implode("\n", array_map(function (Nameserver $nameserver): string {
            $addresses = $nameserver->addresses;
            sort($addresses);

            return trim($nameserver->hostname.' '.implode(' ', $addresses));
        }, $nameservers));
    }

    private function currentSignature(Domain $domain): string
    {
        $nameservers = [];

        foreach ($domain->nameservers()->get() as $nameserver) {
            $nameservers[] = new Nameserver($nameserver->hostname, array_values(array_filter([$nameserver->ipv4, $nameserver->ipv6])));
        }

        return $this->signature($nameservers);
    }

    private function ds(DomainDsRecord $record): DsData
    {
        return new DsData($record->key_tag, $record->algorithm, $record->digest_type, $record->digest);
    }

    private function account(Domain $domain): Account
    {
        return $domain->account()->firstOrFail();
    }

    private function tld(Domain $domain): Tld
    {
        return $domain->tld()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function audit(string $event, Domain $domain, User $user, array $context = []): void
    {
        Audit::record($event, $user, ['domain' => $domain->name] + $context, $domain->account_id);
    }
}
