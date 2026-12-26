<?php

namespace App\Registry\Ovh;

use App\Enums\DriftField;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend as BackendName;
use App\Models\Tld;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DnskeyData;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DomainSnapshot;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\RegistrySnapshot;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferRequest;
use App\Registry\Data\TransferState;
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use App\Registry\RegistryErrorKind;
use App\Settings\Groups\RegistrySettings;
use Carbon\CarbonImmutable;
use SensitiveParameter;
use Throwable;

/**
 * .ovh and the other endings OVH sells (P28).
 *
 * Two things make OVH different from the other adapters. Ordering goes through a **shopping cart**, which is also
 * how the price OVH will charge is learned before anything is bought — a quote that no longer matches the catalogue
 * stops the order instead of spending an unexpected amount. And the registry work itself is **asynchronous**: OVH
 * takes the order and runs a task afterwards, so a registration or a transfer parks the operation in the pipeline's
 * `waiting` status until `registry:poll-ovh-tasks` sees the task done. Neither is a failure and nothing is refunded.
 */
class OvhBackend implements RegistryBackend
{
    public function __construct(
        private readonly OvhApi $api,
        private readonly OvhCart $cart,
        private readonly OvhContacts $contacts,
        private readonly OvhTasks $tasks,
        private readonly RegistrySettings $settings,
    ) {}

    public function check(array $domains): array
    {
        $results = [];

        foreach ($domains as $domain) {
            try {
                $results[$domain] = $this->cart->availability($domain, $this->catalogueCostCents($domain, PriceAction::Register, 1));
            } catch (RegistryError $error) {
                // One name OVH can't answer for must not lose the others: it is left out, and asked about again.
                if ($error->kind === RegistryErrorKind::Retryable) {
                    continue;
                }

                // A name OVH refuses can't be had; trouble with our account says nothing about the name.
                $results[$domain] = $error->kind === RegistryErrorKind::Permanent
                    ? new Availability($domain, false, false, $error->getMessage())
                    : Availability::unknown($domain, $error->getMessage());
            }
        }

        return $results;
    }

    public function register(RegisterRequest $request): DomainInfo
    {
        $nameservers = $request->nameservers === [] ? $this->defaultNameservers() : $request->nameservers;

        $prepared = $this->cart->prepare($request->domain, $request->years, 'create', [
            'OWNER_CONTACT' => $this->contactUrn($request->contacts),
            'ACCEPT_CONDITIONS' => true,
            'DOMAIN' => $request->domain,
            'DNS' => array_map(fn (Nameserver $nameserver): array => ['host' => $nameserver->hostname], array_slice($nameservers, 0, 5)),
        ] + $this->accountRoles());

        $this->cart->guardPrice($request->domain, $prepared['price_cents'], $this->catalogueCostCents($request->domain, PriceAction::Register, $request->years));

        $orderId = $this->cart->checkout($prepared['cart_id']);

        return $this->awaitTask($request->domain, 'register', $orderId);
    }

    public function renew(string $domain, int $years, CarbonImmutable $currentExpiry): DomainInfo
    {
        // A renewal must start from the expiry Northname knows about, or a repeated run would add a second period.
        $current = $this->info($domain);

        if ($current->expiresAt === null || $current->expiresAt->toDateString() !== $currentExpiry->toDateString()) {
            throw RegistryError::permanent(
                'ovh_expiry_moved',
                sprintf(
                    '%s now expires on %s, not %s, so it was not renewed again.',
                    $domain,
                    $current->expiresAt?->toDateString() ?? 'an unknown date',
                    $currentExpiry->toDateString(),
                ),
            );
        }

        $prepared = $this->cart->prepare($domain, $years, 'renew', ['DOMAIN' => $domain]);
        $this->cart->guardPrice($domain, $prepared['price_cents'], $this->catalogueCostCents($domain, PriceAction::Renew, $years));
        $orderId = $this->cart->checkout($prepared['cart_id']);

        return $this->awaitTask($domain, 'renew', $orderId);
    }

    /**
     * OVH's catalogue has a restore price, but its API for restoring hasn't been checked (P42), so a person restores
     * the domain in OVH's control panel. Retrying afterwards finds the new expiry date and finishes.
     */
    public function restore(string $domain, CarbonImmutable $currentExpiry): DomainInfo
    {
        throw RegistryError::needsHuman(
            RegistryError::NOT_SUPPORTED,
            "Restore {$domain} by hand in OVH's control panel, then press \"Retry now\": the retry sees the new expiry date and finishes the order.",
        );
    }

    public function transfer(TransferRequest $request): TransferInfo
    {
        $prepared = $this->cart->prepare($request->domain, $request->years, 'transfer', [
            'OWNER_CONTACT' => $request->contacts === null ? null : $this->contactUrn($request->contacts),
            'ACCEPT_CONDITIONS' => true,
            'DOMAIN' => $request->domain,
            'AUTH_INFO' => $request->authCode,
        ] + $this->accountRoles());

        $this->cart->guardPrice($request->domain, $prepared['price_cents'], $this->catalogueCostCents($request->domain, PriceAction::Transfer, $request->years));
        $orderId = $this->cart->checkout($prepared['cart_id']);

        $task = $this->openTask($request->domain);

        if ($task !== null) {
            $this->tasks->record($request->domain, $task, 'transfer', $orderId);
        }

        return new TransferInfo($request->domain, TransferState::Pending, null, $orderId);
    }

    public function transferStatus(string $domain): TransferInfo
    {
        $task = $this->latestTask($domain, 'transfer');

        if ($task !== null && mb_strtolower((string) ($task['status'] ?? '')) === 'error') {
            return new TransferInfo($domain, TransferState::Cancelled);
        }

        try {
            $info = $this->info($domain);
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return new TransferInfo($domain, $task === null ? TransferState::Cancelled : TransferState::Pending);
            }

            throw $error;
        }

        // The domain is in the account: either the transfer finished, or it is still running at the registry.
        return $task !== null && ! in_array(mb_strtolower((string) ($task['status'] ?? '')), ['done', 'cancelled'], true)
            ? new TransferInfo($domain, TransferState::Pending)
            : new TransferInfo($domain, TransferState::Completed, $info->expiresAt);
    }

    public function info(string $domain): DomainInfo
    {
        return $this->describe($domain)[0];
    }

    /**
     * Reconciliation (P43): `/domain` lists the account in one call, then each domain is read like info(), with its
     * renewal setting, until the time runs out. A domain OVH can't read right now is unreadable, not missing.
     */
    public function snapshot(array $domains, float $deadline): RegistrySnapshot
    {
        $account = [];

        foreach ($this->api->get('/domain') as $name) {
            if (is_string($name) && $name !== '') {
                $account[] = mb_strtolower($name);
            }
        }

        $inAccount = array_flip($account);
        $found = [];
        $missing = [];
        $unreadable = [];
        $unreached = [];

        foreach ($domains as $index => $domain) {
            if ($index > 0 && microtime(true) >= $deadline) {
                $unreached = array_slice($domains, $index);

                break;
            }

            $name = mb_strtolower($domain);

            if (! isset($inAccount[$name])) {
                $missing[] = $name;

                continue;
            }

            try {
                [$info, $autoRenew] = $this->describe($name);
            } catch (RegistryError $error) {
                $unreadable[$name] = $error->getMessage();

                continue;
            }

            $fields = [DriftField::Expiry, DriftField::Status, DriftField::Nameservers, DriftField::Ds, DriftField::Lock];

            if ($autoRenew !== null) {
                $fields[] = DriftField::AutoRenew;
            }

            $found[$name] = new DomainSnapshot($info, $fields, $autoRenew);
        }

        return new RegistrySnapshot($found, $missing, $unreadable, $unreached, $account);
    }

    /**
     * The domain, and whether OVH renews it by itself: its service's automatic renewal, unless it is set to be
     * deleted at expiry. Null when OVH doesn't say.
     *
     * @return array{0: DomainInfo, 1: bool|null}
     */
    private function describe(string $domain): array
    {
        $domainPath = '/domain/'.rawurlencode($domain);
        $payload = $this->api->get($domainPath);
        $service = $this->serviceInfo($domain);
        $renew = is_array($service['renew'] ?? null) ? $service['renew'] : null;
        $autoRenew = $renew === null || ! is_bool($renew['automatic'] ?? null)
            ? null
            : $renew['automatic'] && ($renew['deleteAtExpiration'] ?? false) !== true;

        $nameservers = [];

        foreach ($this->api->get($domainPath.'/nameServer') as $id) {
            if (! is_numeric($id)) {
                continue;
            }

            $entry = $this->api->get($domainPath.'/nameServer/'.(int) $id);
            $host = $entry['host'] ?? null;

            if (is_string($host) && $host !== '') {
                $nameservers[] = new Nameserver($host);
            }
        }

        return [new DomainInfo(
            domain: mb_strtolower((string) ($payload['domain'] ?? $domain)),
            registryId: null,
            createdAt: $this->time($service['creation'] ?? null),
            expiresAt: $this->time($service['expiration'] ?? null),
            nameservers: $nameservers,
            transferLocked: mb_strtolower((string) ($payload['transferLockStatus'] ?? 'unlocked')) === 'locked',
            dsRecords: $this->dsRecords($domain),
            statuses: [mb_strtolower((string) ($payload['state'] ?? 'ok'))],
        ), $autoRenew];
    }

    public function setNameservers(string $domain, array $nameservers): void
    {
        $payload = $this->api->post('/domain/'.rawurlencode($domain).'/nameServers/update', [
            'nameServers' => array_map(
                fn (Nameserver $nameserver): array => array_filter([
                    'host' => $nameserver->hostname,
                    'ip' => $nameserver->addresses[0] ?? null,
                ], fn (mixed $value): bool => $value !== null),
                array_slice($nameservers, 0, 5),
            ),
        ]);

        $this->recordIfTask($domain, $payload, 'nameservers');
    }

    /**
     * Keeps the holder's own details current at OVH, and points the roles OVH insists on running through an account
     * at the shop's own handle. The record is the one OVH has for this domain: a domain that was moved between accounts here
     * (P66) keeps it. A **different** holder is changeHolder().
     */
    public function setContacts(string $domain, ContactSet $contacts): void
    {
        $owner = $this->api->get('/domain/'.rawurlencode($domain))['whoisOwner'] ?? null;
        $ownerId = is_numeric($owner) ? (int) $owner : $this->contacts->ownerId($contacts);
        $this->contacts->refresh($ownerId, $contacts->registrant);

        $nic = $this->accountNic();

        if ($nic === null) {
            return;
        }

        $payload = $this->api->post('/domain/'.rawurlencode($domain).'/changeContact', [
            'contactAdmin' => $nic,
            'contactTech' => $nic,
            'contactBilling' => $nic,
        ]);

        $this->recordIfTask($domain, $payload, 'contacts');
    }

    /**
     * Another holder is a trade at OVH, with an order of its own and the consent of both sides, and its API for that
     * hasn't been checked. A person does it in the control panel and then presses "Done by hand" on the operation.
     */
    public function changeHolder(string $domain, ContactSet $contacts, #[SensitiveParameter] ?string $key = null): HolderChangeState
    {
        throw RegistryError::needsHuman(
            RegistryError::NOT_SUPPORTED,
            "Change the owner of {$domain} by hand in OVH's control panel (OVH asks the old and the new holder). The new holder is under Registry → Holder changes. Then press \"Done by hand\" here, or cancel this if it can't be done.",
        );
    }

    /**
     * **OVH takes the DNSKEY, not the DS record.** Its `/dsRecord` endpoint is given the public keys and OVH works
     * out the DS itself. Zones on Northname DNS (P41) send their key along with the DS record, and that is published;
     * a DS record typed in on its own can't be turned into a key, so rather than publish something wrong that asks
     * for a person (DNSSEC is then set in the OVH panel).
     */
    public function addDs(string $domain, DsData $ds): void
    {
        $existing = $this->dsRecords($domain);

        foreach ($existing as $record) {
            if ($record->equals($ds)) {
                return; // Already published: adding it again is not an error.
            }
        }

        // The key must be the one the DS record was made from, or OVH would publish something else than asked.
        $fromKey = $ds->key !== null && in_array($ds->digestType, [2, 4], true) && $ds->key->ds($domain, $ds->digestType)->equals($ds);

        if (! $fromKey) {
            throw RegistryError::needsHuman(
                'ovh_dnssec_needs_dnskey',
                sprintf(
                    'OVH publishes DNSSEC from the DNSKEY, not from a DS record, so key %d for %s has to be entered in the OVH control panel.',
                    $ds->keyTag,
                    $domain,
                ),
            );
        }

        $this->putDsRecords($domain, [...$existing, $ds]);
    }

    /**
     * OVH is given the remaining set, and an empty set turns DNSSEC off. A record that was never there is not an
     * error.
     */
    public function removeDs(string $domain, DsData $ds): void
    {
        $existing = $this->dsRecords($domain);
        $kept = array_values(array_filter($existing, fn (DsData $record): bool => ! $record->equals($ds)));

        if (count($kept) === count($existing)) {
            return;
        }

        $this->putDsRecords($domain, $kept);
    }

    public function setLock(string $domain, bool $locked): void
    {
        $payload = $this->api->put('/domain/'.rawurlencode($domain), ['transferLockStatus' => $locked ? 'locked' : 'unlocked']);

        $this->recordIfTask($domain, $payload, 'lock');
    }

    public function authCode(string $domain): string
    {
        // A string-typed OVH endpoint answers with a bare JSON string, which the API client hands over as `value`.
        $payload = $this->api->get('/domain/'.rawurlencode($domain).'/authInfo');
        $code = $payload['value'] ?? $payload['authInfo'] ?? null;

        if (! is_string($code) || $code === '') {
            throw RegistryError::needsHuman('ovh_bad_response', "OVH returned no transfer code for {$domain}.");
        }

        return $code;
    }

    public function listDomains(): array
    {
        $domains = [];

        foreach ($this->api->get('/domain') as $name) {
            if (! is_string($name) || $name === '') {
                continue;
            }

            try {
                $domains[] = $this->info($name);
            } catch (RegistryError) {
                // A domain that cannot be read right now is left out rather than breaking the whole list.
            }
        }

        return $domains;
    }

    /**
     * An order is placed, but the registry work is a task. If it is already done the domain can be read at once;
     * otherwise the operation waits, which is a normal state and never refunds anything.
     */
    private function awaitTask(string $domain, string $function, ?string $orderId): DomainInfo
    {
        $taskId = $this->openTask($domain);

        if ($taskId !== null) {
            $this->tasks->record($domain, $taskId, $function, $orderId);
        }

        try {
            return $this->info($domain);
        } catch (RegistryError $error) {
            if (! $error->isNotFound()) {
                throw $error;
            }
        }

        throw RegistryError::waiting(
            'ovh_task_pending',
            sprintf('OVH accepted the %s of %s (order %s) and is working on it. It finishes on its own.', $function, $domain, $orderId ?? '—'),
        );
    }

    /**
     * The newest task OVH is running for a domain, if any.
     */
    private function openTask(string $domain, ?string $function = null): ?int
    {
        $task = $this->latestTask($domain, $function);
        $id = $task['id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function latestTask(string $domain, ?string $function): ?array
    {
        try {
            $ids = $this->api->get('/domain/'.rawurlencode($domain).'/task'.($function === null ? '' : '?function='.rawurlencode($function)));
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return null;
            }

            throw $error;
        }

        $ids = array_values(array_filter($ids, 'is_numeric'));

        if ($ids === []) {
            return null;
        }

        $newest = max(array_map('intval', $ids));

        try {
            return $this->api->get('/domain/'.rawurlencode($domain).'/task/'.$newest);
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return null;
            }

            throw $error;
        }
    }

    /**
     * Some OVH answers are a task of their own; those are remembered so the poller can follow them.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function recordIfTask(string $domain, array $payload, string $function): void
    {
        $id = $payload['id'] ?? $payload['taskId'] ?? null;

        if (is_numeric($id)) {
            $this->tasks->record($domain, (int) $id, $function);
        }
    }

    /**
     * The keys OVH publishes, each as the SHA-256 DS record a registry would show for it, carrying the key itself so
     * the set can be sent back whole.
     *
     * @return list<DsData>
     */
    private function dsRecords(string $domain): array
    {
        try {
            $payload = $this->api->get('/domain/'.rawurlencode($domain).'/dsRecord');
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return [];
            }

            throw $error;
        }

        $records = [];

        foreach ($payload as $id) {
            if (! is_numeric($id)) {
                continue;
            }

            $entry = $this->api->get('/domain/'.rawurlencode($domain).'/dsRecord/'.(int) $id);
            $publicKey = $entry['publicKey'] ?? null;

            if (! is_string($publicKey) || $publicKey === '' || base64_decode($publicKey, true) === false) {
                continue;
            }

            $key = new DnskeyData((int) ($entry['flags'] ?? 257), (int) ($entry['algorithm'] ?? 13), $publicKey);
            $records[] = $key->ds($domain);
        }

        return $records;
    }

    /**
     * OVH replaces the whole set at once, so what stays is sent in full and an empty list turns DNSSEC off.
     *
     * @param  list<DsData>  $records
     */
    private function putDsRecords(string $domain, array $records): void
    {
        $keys = [];

        foreach ($records as $ds) {
            if ($ds->key === null) {
                throw RegistryError::needsHuman('ovh_dnssec_needs_dnskey', "OVH needs every DNSSEC key of {$domain} in full; change them in the OVH control panel.");
            }

            $keys[] = [
                'tag' => $ds->key->keyTag(),
                'algorithm' => $ds->key->algorithm,
                'flags' => $ds->key->flags,
                'publicKey' => $ds->key->publicKey,
            ];
        }

        $payload = $this->api->post('/domain/'.rawurlencode($domain).'/dsRecord', ['keys' => $keys]);

        $this->recordIfTask($domain, $payload, 'dnssec');
    }

    /**
     * Creation and expiry live on the service, not on the domain itself.
     *
     * @return array<array-key, mixed>
     */
    private function serviceInfo(string $domain): array
    {
        try {
            return $this->api->get('/domain/'.rawurlencode($domain).'/serviceInfos');
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return [];
            }

            throw $error;
        }
    }

    /**
     * OVH needs its own URN for a contact in a cart configuration.
     */
    private function contactUrn(ContactSet $contacts): string
    {
        return '/me/contact/'.$this->contacts->ownerId($contacts);
    }

    /**
     * The admin and technical roles OVH insists on running through an account, where the shop's handle is set.
     *
     * @return array<string, string>
     */
    private function accountRoles(): array
    {
        $nic = $this->accountNic();

        return $nic === null ? [] : ['ADMIN_ACCOUNT' => $nic, 'TECH_ACCOUNT' => $nic];
    }

    private function accountNic(): ?string
    {
        return $this->settings->ovhAccountNic();
    }

    /**
     * @return list<Nameserver>
     */
    private function defaultNameservers(): array
    {
        $hosts = config()->array('northname.registry.default_nameservers');

        return array_values(array_map(
            fn (mixed $host): Nameserver => new Nameserver((string) $host),
            array_filter($hosts, 'is_string'),
        ));
    }

    /**
     * What the catalogue says this should cost, so an unexpected quote can be caught before it is paid.
     */
    private function catalogueCostCents(string $domain, PriceAction $action, int $years): ?int
    {
        $ending = mb_strtolower((string) (explode('.', $domain, 2)[1] ?? ''));

        $tld = Tld::query()
            ->where('name', $ending)
            ->where('backend', BackendName::Ovh->value)
            ->first();

        if ($tld === null) {
            return null;
        }

        $cost = $tld->costs()->where('action', $action->value)->where('years', $years)->value('cost_cents');

        return is_numeric($cost) ? (int) $cost : null;
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
