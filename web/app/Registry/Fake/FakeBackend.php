<?php

namespace App\Registry\Fake;

use App\Enums\DriftField;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DomainSnapshot;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\RegistrySnapshot;
use App\Registry\Data\TransferAway;
use App\Registry\Data\TransferAwayList;
use App\Registry\Data\TransferAwayState;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferRequest;
use App\Registry\Data\TransferState;
use App\Registry\HidesHolders;
use App\Registry\HoldsDomains;
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use App\Registry\TransfersAway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * In-memory registry for tests. It behaves like a strict registry: renewals need the current expiry date,
 * transfers need the right auth code and complete later, and unknown domains are "not found". Tests can mark
 * names as taken, queue failures (also "the change was made but the answer was lost") and count calls. It also
 * reports and denies transfers away (P49), which tests start with requestTransferAway(), and keeps domains in
 * redemption (P42, inRedemption()), which only a restore brings back.
 *
 * For reconciliation (P43) it lists its whole account like Dynadot and OVH, or, after withoutAccountListing(), is asked
 * one domain at a time like Traficom. It can renew a domain on its own (renewsByItself()), and tests change what it
 * holds behind Northname's back with moveExpiry() and drop().
 *
 * A change of holder (P66) goes through at once, unless the registry wants the present holder's key first, like Traficom
 * (needsHolderKey()).
 *
 * It hides and shows holders like Dynadot (P67), and says how a domain stands once that has been set; hides() changes it
 * behind Northname's back.
 */
class FakeBackend implements HidesHolders, HoldsDomains, RegistryBackend, TransfersAway
{
    /** @var array<string, bool> Domain => whether its holder is kept out of the public record */
    private array $hidden = [];

    /** @var array<string, true> Domains on hold for abuse (clientHold, P48) */
    private array $held = [];

    /** @var array<string, array<string, TransferAwayState>> Domain => reference => state */
    private array $transfersAway = [];

    /** @var array<string, true> Domains the registry holds in redemption */
    private array $redemption = [];

    /** @var array<string, true> Domains the registry renews on its own */
    private array $renewsByItself = [];

    private bool $listsAccount = true;

    /** @var array<string, string> Domain => the key its present holder has to pass on */
    private array $holderKeys = [];

    /** @var array<string, string> Domain => the name of the holder it was given to */
    private array $holders = [];

    /**
     * @var array<string, array{registry_id: string, created_at: CarbonImmutable, expires_at: CarbonImmutable, nameservers: list<Nameserver>, locked: bool, ds: list<DsData>, auth_code: string}>
     */
    private array $domains = [];

    /** @var array<string, true> */
    private array $taken = [];

    /** @var array<string, string> */
    private array $transferable = [];

    /** @var array<string, TransferState> */
    private array $transfers = [];

    /** @var array<string, list<array{error: RegistryError, after_action: bool}>> */
    private array $failures = [];

    /** @var list<array{method: string, domain: ?string}> */
    private array $calls = [];

    private int $sequence = 0;

    /**
     * What it holds, for a demo that goes on from one request to the next (App\Demo\DemoRegistry). What only tests ask about,
     * like the calls it got, isn't part of that.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return array_diff_key(get_object_vars($this), ['calls' => true, 'failures' => true]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        foreach (array_intersect_key($data, get_class_vars(self::class)) as $property => $value) {
            $this->{$property} = $value;
        }
    }

    public function taken(string ...$domains): static
    {
        foreach ($domains as $domain) {
            $this->taken[$this->normalize($domain)] = true;
        }

        return $this;
    }

    /**
     * Names somebody had that nobody has any more.
     */
    public function released(string ...$domains): static
    {
        foreach ($domains as $domain) {
            unset($this->taken[$this->normalize($domain)]);
        }

        return $this;
    }

    /**
     * A domain that is already in the registrar account.
     */
    public function withDomain(string $domain, ?CarbonImmutable $expiresAt = null, #[SensitiveParameter] ?string $authCode = null): static
    {
        $now = CarbonImmutable::now();
        $this->store($this->normalize($domain), $now, $expiresAt ?? $now->addYear(), $authCode);

        return $this;
    }

    /**
     * A domain at another registrar that can be transferred in with this auth code.
     */
    public function transferable(string $domain, #[SensitiveParameter] string $authCode): static
    {
        $this->transferable[$this->normalize($domain)] = $authCode;

        return $this;
    }

    public function completeTransfer(string $domain, int $years = 1): void
    {
        $name = $this->normalize($domain);
        $now = CarbonImmutable::now();
        $this->transfers[$name] = TransferState::Completed;
        $this->store($name, $now, $now->addYearsNoOverflow($years));
    }

    public function rejectTransfer(string $domain): void
    {
        $this->transfers[$this->normalize($domain)] = TransferState::Rejected;
    }

    /**
     * The registry emails the present holder this key, and gives the domain to somebody else only with it.
     */
    public function needsHolderKey(string $domain, #[SensitiveParameter] string $key): static
    {
        $this->holderKeys[$this->normalize($domain)] = $key;

        return $this;
    }

    /**
     * Who the domain was last given to; null while it has its first holder.
     */
    public function holderOf(string $domain): ?string
    {
        return $this->holders[$this->normalize($domain)] ?? null;
    }

    /**
     * Another registrar asks for a domain in this account; it waits to be denied, like a gTLD transfer (P49).
     */
    public function requestTransferAway(string $domain, string $reference = 'AWAY-1'): static
    {
        $this->transfersAway[$this->normalize($domain)][$reference] = TransferAwayState::Pending;

        return $this;
    }

    /**
     * The transfer away goes through: the domain leaves this account.
     */
    public function completeTransferAway(string $domain, string $reference = 'AWAY-1'): void
    {
        $name = $this->normalize($domain);
        $this->transfersAway[$name][$reference] = TransferAwayState::Completed;
        unset($this->domains[$name]);
    }

    public function transferAwayState(string $domain, string $reference = 'AWAY-1'): ?TransferAwayState
    {
        return $this->transfersAway[$this->normalize($domain)][$reference] ?? null;
    }

    /**
     * The grace period is over and the registry holds the domain in redemption: renewing is refused, restoring works.
     */
    public function inRedemption(string $domain): static
    {
        $this->redemption[$this->requireDomain($domain)] = true;

        return $this;
    }

    public function isInRedemption(string $domain): bool
    {
        return isset($this->redemption[$this->normalize($domain)]);
    }

    /**
     * The domain's expiry date as the registry has it.
     */
    public function expiryOf(string $domain): ?CarbonImmutable
    {
        return $this->domains[$this->normalize($domain)]['expires_at'] ?? null;
    }

    /**
     * Asked one domain at a time, like Traficom, which can't list a registrar's domains (P43).
     */
    public function withoutAccountListing(): static
    {
        $this->listsAccount = false;

        return $this;
    }

    /**
     * The registry renews the domain by itself at expiry, charged to the registrar (Dynadot's renew option, OVH's
     * automatic renewal, Traficom's autorenew).
     */
    public function renewsByItself(string $domain, bool $on = true): static
    {
        $name = $this->requireDomain($domain);

        if ($on) {
            $this->renewsByItself[$name] = true;
        } else {
            unset($this->renewsByItself[$name]);
        }

        return $this;
    }

    /**
     * Someone changed the expiry date at the registry, outside Northname.
     */
    public function moveExpiry(string $domain, CarbonImmutable $expiresAt): static
    {
        $this->domains[$this->requireDomain($domain)]['expires_at'] = $expiresAt;

        return $this;
    }

    /**
     * Someone hid the holder, or made them public, at the registry.
     */
    public function hides(string $domain, bool $hidden = true): static
    {
        $this->hidden[$this->requireDomain($domain)] = $hidden;

        return $this;
    }

    /**
     * Whether the public record hides the domain's holder; null when nobody has said.
     */
    public function isHidden(string $domain): ?bool
    {
        return $this->hidden[$this->normalize($domain)] ?? null;
    }

    /**
     * The domain is no longer in this account: moved to another registrar, or deleted.
     */
    public function drop(string $domain): static
    {
        $name = $this->requireDomain($domain);
        unset($this->domains[$name], $this->redemption[$name], $this->renewsByItself[$name]);

        return $this;
    }

    public function transfersAway(string $domain): TransferAwayList
    {
        $lost = $this->begin('transfersAway', $domain);
        $name = $this->normalize($domain);
        $transfers = [];

        foreach ($this->transfersAway[$name] ?? [] as $reference => $state) {
            $transfers[] = new TransferAway((string) $reference, $state, $state->value);
        }

        $this->deliver($lost);

        return new TransferAwayList($name, $transfers, isset($this->domains[$name]));
    }

    public function denyTransferAway(string $domain, string $reference): void
    {
        $lost = $this->begin('denyTransferAway', $domain);
        $name = $this->requireDomain($domain);

        if (($this->transfersAway[$name][$reference] ?? null) !== TransferAwayState::Pending) {
            throw RegistryError::permanent(RegistryError::OBJECT_NOT_FOUND, "No transfer away {$reference} is waiting for {$name}.");
        }

        $this->transfersAway[$name][$reference] = TransferAwayState::Closed;
        $this->deliver($lost);
    }

    /**
     * Make the next call to $method fail. With $afterAction the registry makes the change first and only the
     * answer is lost, like a timeout after the registry has committed.
     */
    public function failNext(string $method, RegistryError $error, bool $afterAction = false): static
    {
        $this->failures[$method][] = ['error' => $error, 'after_action' => $afterAction];

        return $this;
    }

    /**
     * @return list<array{method: string, domain: ?string}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    public function callCount(string $method): int
    {
        $count = 0;

        foreach ($this->calls as $call) {
            if ($call['method'] === $method) {
                $count++;
            }
        }

        return $count;
    }

    public function has(string $domain): bool
    {
        return isset($this->domains[$this->normalize($domain)]);
    }

    public function check(array $domains): array
    {
        $lost = $this->begin('check', null);
        $results = [];

        foreach ($domains as $domain) {
            $name = $this->normalize($domain);
            $available = ! isset($this->taken[$name]) && ! isset($this->domains[$name]) && ! isset($this->transferable[$name]);
            $results[$name] = new Availability($name, $available, reason: $available ? null : 'in use');
        }

        $this->deliver($lost);

        return $results;
    }

    public function register(RegisterRequest $request): DomainInfo
    {
        $lost = $this->begin('register', $request->domain);
        $name = $this->normalize($request->domain);

        if (isset($this->taken[$name]) || isset($this->domains[$name])) {
            throw RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, "{$name} is not available for registration.");
        }

        $now = CarbonImmutable::now();
        $this->store($name, $now, $now->addYearsNoOverflow($request->years), null, $request->nameservers);
        $this->deliver($lost);

        return $this->describe($name);
    }

    public function renew(string $domain, int $years, CarbonImmutable $currentExpiry): DomainInfo
    {
        $lost = $this->begin('renew', $domain);
        $name = $this->requireDomain($domain);

        if (isset($this->redemption[$name])) {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, "{$name} is in redemption: it can only be restored.");
        }

        if ($this->domains[$name]['expires_at']->toDateString() !== $currentExpiry->toDateString()) {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, "The current expiry date given for {$name} does not match the registry.");
        }

        $this->domains[$name]['expires_at'] = $this->domains[$name]['expires_at']->addYearsNoOverflow($years);
        $this->deliver($lost);

        return $this->describe($name);
    }

    public function restore(string $domain, CarbonImmutable $currentExpiry): DomainInfo
    {
        $lost = $this->begin('restore', $domain);
        $name = $this->requireDomain($domain);

        if (! isset($this->redemption[$name])) {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, "{$name} is not in redemption, so there is nothing to restore.");
        }

        if ($this->domains[$name]['expires_at']->toDateString() !== $currentExpiry->toDateString()) {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, "The expiry date given for {$name} does not match the registry.");
        }

        unset($this->redemption[$name]);
        $this->domains[$name]['expires_at'] = $this->domains[$name]['expires_at']->addYearNoOverflow();
        $this->deliver($lost);

        return $this->describe($name);
    }

    public function transfer(TransferRequest $request): TransferInfo
    {
        $lost = $this->begin('transfer', $request->domain);
        $name = $this->normalize($request->domain);

        if (isset($this->domains[$name])) {
            throw RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, "{$name} is already in this registrar account.");
        }

        $expected = $this->transferable[$name] ?? null;

        if ($expected === null) {
            throw RegistryError::permanent(RegistryError::OBJECT_NOT_FOUND, "{$name} does not exist at the registry.");
        }

        if (! hash_equals($expected, $request->authCode)) {
            throw RegistryError::permanent(RegistryError::AUTH_CODE_INVALID, "The auth code for {$name} was not accepted.");
        }

        $this->transfers[$name] = TransferState::Pending;
        $this->deliver($lost);

        return new TransferInfo($name, TransferState::Pending);
    }

    public function transferStatus(string $domain): TransferInfo
    {
        $lost = $this->begin('transferStatus', $domain);
        $name = $this->normalize($domain);
        $state = $this->transfers[$name] ?? null;

        if ($state === null) {
            throw RegistryError::permanent(RegistryError::OBJECT_NOT_FOUND, "No transfer is known for {$name}.");
        }

        $this->deliver($lost);
        $info = isset($this->domains[$name]) ? $this->describe($name) : null;

        return new TransferInfo($name, $state, $info?->expiresAt, $info?->registryId);
    }

    public function info(string $domain): DomainInfo
    {
        $lost = $this->begin('info', $domain);
        $name = $this->requireDomain($domain);
        $this->deliver($lost);

        return $this->describe($name);
    }

    public function setNameservers(string $domain, array $nameservers): void
    {
        $lost = $this->begin('setNameservers', $domain);
        $name = $this->requireDomain($domain);
        $this->domains[$name]['nameservers'] = $nameservers;
        $this->deliver($lost);
    }

    public function setContacts(string $domain, ContactSet $contacts): void
    {
        $lost = $this->begin('setContacts', $domain);
        $this->requireDomain($domain);
        $this->deliver($lost);
    }

    public function changeHolder(string $domain, ContactSet $contacts, #[SensitiveParameter] ?string $key = null): HolderChangeState
    {
        $lost = $this->begin('changeHolder', $domain);
        $name = $this->requireDomain($domain);
        $expected = $this->holderKeys[$name] ?? null;

        if ($expected !== null && $key === null) {
            $this->deliver($lost);

            return HolderChangeState::KeySent;
        }

        if ($expected !== null && ! hash_equals($expected, (string) $key)) {
            throw RegistryError::permanent(RegistryError::HOLDER_KEY_INVALID, "The holder's key for {$name} was not accepted.");
        }

        unset($this->holderKeys[$name]);
        $this->holders[$name] = $contacts->registrant->name;
        $this->deliver($lost);

        return HolderChangeState::Done;
    }

    public function addDs(string $domain, DsData $ds): void
    {
        $lost = $this->begin('addDs', $domain);
        $name = $this->requireDomain($domain);

        $exists = array_filter($this->domains[$name]['ds'], fn (DsData $existing): bool => $existing->equals($ds)) !== [];

        if (! $exists) {
            $this->domains[$name]['ds'][] = $ds;
        }

        $this->deliver($lost);
    }

    public function removeDs(string $domain, DsData $ds): void
    {
        $lost = $this->begin('removeDs', $domain);
        $name = $this->requireDomain($domain);
        $this->domains[$name]['ds'] = array_values(
            array_filter($this->domains[$name]['ds'], fn (DsData $existing): bool => ! $existing->equals($ds)),
        );
        $this->deliver($lost);
    }

    public function setLock(string $domain, bool $locked): void
    {
        $lost = $this->begin('setLock', $domain);
        $name = $this->requireDomain($domain);
        $this->domains[$name]['locked'] = $locked;
        $this->deliver($lost);
    }

    public function setPrivacy(string $domain, bool $hidden): void
    {
        $lost = $this->begin('setPrivacy', $domain);
        $this->hidden[$this->requireDomain($domain)] = $hidden;
        $this->deliver($lost);
    }

    public function setHold(string $domain, bool $held): void
    {
        $lost = $this->begin('setHold', $domain);
        $name = $this->requireDomain($domain);

        if ($held) {
            $this->held[$name] = true;
        } else {
            unset($this->held[$name]);
        }

        $this->deliver($lost);
    }

    public function isHeld(string $domain): bool
    {
        return isset($this->held[$this->normalize($domain)]);
    }

    public function authCode(string $domain): string
    {
        $lost = $this->begin('authCode', $domain);
        $name = $this->requireDomain($domain);
        $this->deliver($lost);

        return $this->domains[$name]['auth_code'];
    }

    public function listDomains(): array
    {
        $lost = $this->begin('listDomains', null);
        $this->deliver($lost);

        return array_map(fn (string $name): DomainInfo => $this->describe($name), array_keys($this->domains));
    }

    /**
     * Reports everything a registry can: tests switch off what a real one doesn't (withoutAccountListing()). Each domain
     * is asked with info(), so failNext('info') makes one unreadable, and failNext('snapshot') makes the whole answer
     * fail.
     */
    public function snapshot(array $domains, float $deadline): RegistrySnapshot
    {
        $this->deliver($this->begin('snapshot', null));

        $found = [];
        $missing = [];
        $unreadable = [];
        $unreached = [];

        foreach ($domains as $index => $domain) {
            if ($index > 0 && microtime(true) >= $deadline) {
                $unreached = array_slice($domains, $index);

                break;
            }

            $name = $this->normalize($domain);

            try {
                $this->deliver($this->begin('info', $name));
                $this->requireDomain($name);
            } catch (RegistryError $error) {
                if ($error->isNotFound()) {
                    $missing[] = $name;
                } else {
                    $unreadable[$name] = $error->getMessage();
                }

                continue;
            }

            $found[$name] = new DomainSnapshot(
                $this->describe($name),
                [
                    DriftField::Expiry, DriftField::Status, DriftField::Nameservers, DriftField::Ds, DriftField::Lock, DriftField::AutoRenew,
                    ...(isset($this->hidden[$name]) ? [DriftField::Privacy] : []),
                ],
                isset($this->renewsByItself[$name]),
            );
        }

        return new RegistrySnapshot($found, $missing, $unreadable, $unreached, $this->listsAccount ? array_keys($this->domains) : null);
    }

    /**
     * Records the call and applies a queued failure: thrown now, or returned to throw after the change.
     */
    private function begin(string $method, ?string $domain): ?RegistryError
    {
        $this->calls[] = ['method' => $method, 'domain' => $domain === null ? null : $this->normalize($domain)];

        $queue = $this->failures[$method] ?? [];

        if ($queue === []) {
            return null;
        }

        $failure = array_shift($queue);
        $this->failures[$method] = $queue;

        if ($failure['after_action']) {
            return $failure['error'];
        }

        throw $failure['error'];
    }

    private function deliver(?RegistryError $lost): void
    {
        if ($lost !== null) {
            throw $lost;
        }
    }

    private function requireDomain(string $domain): string
    {
        $name = $this->normalize($domain);

        if (! isset($this->domains[$name])) {
            throw RegistryError::permanent(RegistryError::OBJECT_NOT_FOUND, "{$name} is not in this registrar account.");
        }

        return $name;
    }

    /**
     * @param  list<Nameserver>  $nameservers
     */
    private function store(string $name, CarbonImmutable $createdAt, CarbonImmutable $expiresAt, ?string $authCode = null, array $nameservers = []): void
    {
        $this->domains[$name] = [
            'registry_id' => 'FAKE-'.(++$this->sequence),
            'created_at' => $createdAt,
            'expires_at' => $expiresAt,
            'nameservers' => $nameservers,
            'locked' => false,
            'ds' => [],
            'auth_code' => $authCode ?? Str::random(16),
        ];
    }

    private function describe(string $name): DomainInfo
    {
        $domain = $this->domains[$name];

        return new DomainInfo(
            domain: $name,
            registryId: $domain['registry_id'],
            createdAt: $domain['created_at'],
            expiresAt: $domain['expires_at'],
            nameservers: $domain['nameservers'],
            transferLocked: $domain['locked'],
            dsRecords: $domain['ds'],
            statuses: array_merge(match (true) {
                isset($this->redemption[$name]) => ['redemptionPeriod'],
                $domain['locked'] => ['clientTransferProhibited'],
                default => ['ok'],
            }, isset($this->renewsByItself[$name]) ? ['autoRenew'] : [], isset($this->held[$name]) ? ['clientHold'] : []),
            hidden: $this->hidden[$name] ?? null,
        );
    }

    private function normalize(string $domain): string
    {
        return strtolower(rtrim(trim($domain), '.'));
    }
}
