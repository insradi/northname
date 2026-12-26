<?php

namespace App\Registry\Dynadot;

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
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use App\Registry\RegistryErrorKind;
use App\Registry\TransfersAway;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Every ending that isn't .fi or .ax, resold through Dynadot.
 *
 * Limits of the reseller API, all handled here: availability is one domain per request at one request a second
 * (so `check()` works to a time budget and leaves the rest unknown), and Dynadot keeps one DS record set per
 * domain, so removing a DS record clears DNSSEC.
 *
 * Transfers away (P49): `get_transfer_status` with `transfer_type=away` lists the requests, and
 * `authorize_transfer_away` with `authorize=no` denies one by its order ID.
 *
 * WHOIS privacy (P67): a new domain starts with it on, and every answer about a domain says how it stands.
 */
class DynadotBackend implements HidesHolders, RegistryBackend, TransfersAway
{
    /** Dynadot's words for a transfer away that has finished one way or the other; anything else is still open. */
    private const AWAY_APPROVED = ['approved', 'authorized', 'authorised', 'accepted'];

    private const AWAY_COMPLETED = ['completed', 'complete', 'done', 'transferred', 'success'];

    private const AWAY_CLOSED = ['denied', 'rejected', 'declined', 'cancelled', 'canceled', 'failed', 'expired'];

    public function __construct(
        private readonly DynadotApi $api,
        private readonly DynadotContacts $contacts,
    ) {}

    public function check(array $domains): array
    {
        $deadline = microtime(true) + config()->integer('northname.dynadot.search_budget_seconds');
        $results = [];

        foreach ($domains as $domain) {
            if ($results !== [] && microtime(true) >= $deadline) {
                break; // The rest stay unknown: the storefront shows "Try later" and asks again later.
            }

            $payload = $this->api->call('search', ['domain0' => $domain, 'show_price' => '1', 'currency' => 'EUR']);

            foreach ($this->rows($payload, 'SearchResults') as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $name = mb_strtolower((string) ($row['DomainName'] ?? $domain));
                $available = mb_strtolower((string) ($row['Available'] ?? ''));

                if ($available === 'yes' || $available === 'no') {
                    $results[$name] = new Availability(
                        $name,
                        $available === 'yes',
                        $this->isPremium((string) ($row['Price'] ?? '')),
                        is_string($row['Error'] ?? null) ? $row['Error'] : null,
                    );
                }
            }
        }

        return $results;
    }

    public function register(RegisterRequest $request): DomainInfo
    {
        $payload = $this->api->call('register', [
            'domain' => $request->domain,
            'duration' => (string) $request->years,
        ] + $this->contacts->handles($request->contacts));

        $info = new DomainInfo(
            domain: $request->domain,
            registryId: null,
            createdAt: CarbonImmutable::now(),
            expiresAt: $this->time($payload['Expiration'] ?? null),
            nameservers: $request->nameservers,
            statuses: [(string) ($payload['Status'] ?? 'success')],
        );

        if ($request->nameservers !== []) {
            $this->setNameservers($request->domain, $request->nameservers);
        }

        // The answer to an order says little more than when the domain expires. Dynadot locks a new domain and puts it on its
        // own nameservers, so how it is now is asked for. The registration stands, whatever comes of that.
        try {
            return $this->info($request->domain);
        } catch (RegistryError) {
            return $info;
        }
    }

    public function renew(string $domain, int $years, CarbonImmutable $currentExpiry): DomainInfo
    {
        $payload = $this->api->call('renew', [
            'domain' => $domain,
            'duration' => (string) $years,
            // Dynadot refuses the renewal if this isn't the current expiry year, which stops a double renewal.
            'year' => (string) $currentExpiry->year,
        ]);

        return new DomainInfo(
            domain: $domain,
            registryId: null,
            createdAt: null,
            expiresAt: $this->time($payload['Expiration'] ?? null),
            statuses: [(string) ($payload['Status'] ?? 'success')],
        );
    }

    /**
     * Dynadot lists a `restore` command, but its documentation gives no parameters, so a person restores the domain
     * in Dynadot's control panel. Retrying afterwards finds the new expiry date (OperationExecutor) and finishes.
     */
    public function restore(string $domain, CarbonImmutable $currentExpiry): DomainInfo
    {
        throw RegistryError::needsHuman(
            RegistryError::NOT_SUPPORTED,
            "Restore {$domain} by hand in Dynadot's control panel (Dynadot charges the restore fee and a year's renewal), then press \"Retry now\": the retry sees the new expiry date and finishes the order.",
        );
    }

    public function transfer(TransferRequest $request): TransferInfo
    {
        $params = ['domain' => $request->domain, 'auth' => $request->authCode];

        if ($request->contacts !== null) {
            $params += $this->contacts->handles($request->contacts);
        }

        $payload = $this->api->call('transfer', $params);

        return new TransferInfo(
            $request->domain,
            TransferState::Pending,
            null,
            is_scalar($payload['OrderId'] ?? null) ? (string) $payload['OrderId'] : null,
        );
    }

    public function transferStatus(string $domain): TransferInfo
    {
        try {
            $payload = $this->api->call('get_transfer_status', ['domain' => $domain, 'transfer_type' => 'in']);
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                // No transfer order: either it finished and the domain is ours, or it never started.
                return $this->settled($domain);
            }

            throw $error;
        }

        $rows = $this->rows($payload, 'TransferList');
        $first = is_array($rows[0] ?? null) ? $rows[0] : [];
        $status = mb_strtolower((string) ($first['TransferStatus'] ?? ''));
        $orderId = is_scalar($first['OrderId'] ?? null) ? (string) $first['OrderId'] : null;

        return match ($status) {
            'approved' => $this->completed($domain, $orderId),
            'waiting', 'auth code needed' => new TransferInfo($domain, TransferState::Pending, null, $orderId),
            default => $this->settled($domain, $orderId),
        };
    }

    public function info(string $domain): DomainInfo
    {
        $payload = $this->api->call('domain_info', ['domain' => $domain]);

        return $this->describe(is_array($payload['DomainInfo'] ?? null) ? $payload['DomainInfo'] : [], $domain);
    }

    public function setNameservers(string $domain, array $nameservers): void
    {
        $params = ['domain' => $domain];

        foreach (array_slice($nameservers, 0, 13) as $index => $nameserver) {
            $params['ns'.$index] = $nameserver->hostname;
        }

        $this->api->call('set_ns', $params);
    }

    public function setContacts(string $domain, ContactSet $contacts): void
    {
        $this->api->call('set_whois', ['domain' => $domain] + $this->contacts->handles($contacts));
    }

    /**
     * The same command as for a correction. Dynadot sees by the name, organisation and email that it is another holder,
     * and follows ICANN's rules for that by itself: it may ask both to confirm by email.
     */
    public function changeHolder(string $domain, ContactSet $contacts, #[SensitiveParameter] ?string $key = null): HolderChangeState
    {
        $this->setContacts($domain, $contacts);

        return HolderChangeState::Done;
    }

    public function addDs(string $domain, DsData $ds): void
    {
        $this->api->call('set_dnssec', [
            'domain_name' => $domain,
            'key_tag' => (string) $ds->keyTag,
            'algorithm' => (string) $ds->algorithm,
            'digest_type' => (string) $ds->digestType,
            'digest' => $ds->digest,
        ]);
    }

    /**
     * Dynadot keeps one DS record set per domain, so removing one clears DNSSEC for the domain.
     */
    public function removeDs(string $domain, DsData $ds): void
    {
        // The documentation says `domain`, but the API only accepts `domain_name` here.
        $this->api->call('clear_dnssec', ['domain_name' => $domain]);
    }

    /**
     * Dynadot has a command that locks and none that unlocks: the one that gives the transfer code does it on the way when it
     * is asked to (sandbox, 2026-12-23). The code in that answer isn't kept; whoever wants one asks for it.
     */
    public function setLock(string $domain, bool $locked): void
    {
        try {
            $locked
                ? $this->api->call('lock_domain', ['domain' => $domain])
                : $this->api->call('get_transfer_auth_code', ['domain' => $domain, 'unlock_domain_for_transfer' => '1']);
        } catch (RegistryError $error) {
            // Dynadot refuses to lock a locked domain; the pipeline may repeat an operation, so that is not a failure.
            if (str_contains(mb_strtolower($error->getMessage()), 'already')) {
                return;
            }

            if ($locked || $error->kind === RegistryErrorKind::Retryable || $error->isNotFound()) {
                throw $error;
            }

            // Its documentation says that this "requires api skip lock agreement". Without it a person unlocks the domain in the
            // panel, and trying again finds it done: a customer who wants to leave must not be stopped by that.
            if ($this->info($domain)->transferLocked === true) {
                throw RegistryError::needsHuman('dynadot_unlock_refused', "{$error->getMessage()} Unlock {$domain} in Dynadot’s panel, then press “Retry now”. Its API unlocks domains only for accounts that have agreed to its “skip lock” terms.");
            }
        }
    }

    /**
     * Two settings at Dynadot. `option` is its privacy service, whose address then stands in place of the holder's, and
     * `whois_privacy_option` says whether anything is shown at all: "no" is the holder's consent to it. Asking for what is
     * already so is a success there too (sandbox, 2026-12-23).
     */
    public function setPrivacy(string $domain, bool $hidden): void
    {
        $this->api->call('set_privacy', [
            'domain' => $domain,
            'option' => $hidden ? 'full' : 'off',
            'whois_privacy_option' => $hidden ? 'yes' : 'no',
        ]);
    }

    public function authCode(string $domain): string
    {
        $payload = $this->api->call('get_transfer_auth_code', ['domain' => $domain]);

        foreach (['AuthCode', 'TransferAuthCode', 'Auth'] as $key) {
            if (is_string($payload[$key] ?? null) && $payload[$key] !== '') {
                return $payload[$key];
            }
        }

        throw RegistryError::needsHuman('dynadot_bad_response', "Dynadot returned no auth code for {$domain}.");
    }

    /**
     * Dynadot documents the transfer-away list but not every status word in it. A request in a status it doesn't
     * name is treated as still pending: a transfer away exists, and saying so is safer than staying quiet.
     */
    public function transfersAway(string $domain): TransferAwayList
    {
        try {
            $payload = $this->api->call('get_transfer_status', ['domain' => $domain, 'transfer_type' => 'away']);
        } catch (RegistryError $error) {
            if (! $error->isNotFound()) {
                throw $error;
            }

            // No transfer-away order, or no such domain in the account any more.
            return new TransferAwayList($domain, [], $this->inAccount($domain));
        }

        $transfers = [];

        foreach ($this->rows($payload, 'TransferList') as $row) {
            if (! is_array($row) || ! is_scalar($row['OrderId'] ?? null) || trim((string) $row['OrderId']) === '') {
                continue;
            }

            $reference = trim((string) $row['OrderId']);
            $status = mb_strtolower(trim((string) ($row['TransferStatus'] ?? '')));
            $state = match (true) {
                in_array($status, self::AWAY_APPROVED, true) => TransferAwayState::Approved,
                in_array($status, self::AWAY_COMPLETED, true) => TransferAwayState::Completed,
                in_array($status, self::AWAY_CLOSED, true) => TransferAwayState::Closed,
                default => TransferAwayState::Pending,
            };

            $transfers[] = new TransferAway($reference, $state, $status);
        }

        return new TransferAwayList($domain, $transfers, $this->inAccount($domain));
    }

    public function denyTransferAway(string $domain, string $reference): void
    {
        // "no" isn't a word it knows, though it is what one would expect (sandbox, 2026-12-23).
        $this->api->call('authorize_transfer_away', ['domain' => $domain, 'order_id' => $reference, 'authorize' => 'deny']);
    }

    public function listDomains(): array
    {
        $domains = [];

        foreach ($this->accountRows()[0] as $name => $row) {
            $domains[] = $this->describe($row, $name);
        }

        return $domains;
    }

    /**
     * The whole account from `list_domain`, a hundred domains a request (P43): far cheaper than asking domain by domain
     * at one request a second. It carries each domain's own renew option, so a domain Dynadot would renew by itself
     * shows up. DS records aren't in it, and `get_dnssec` isn't documented, so DNSSEC isn't compared here.
     */
    public function snapshot(array $domains, float $deadline): RegistrySnapshot
    {
        [$rows, $complete] = $this->accountRows();

        // Past the last page read, every domain would look missing: no answer is better than that one.
        if (! $complete) {
            throw RegistryError::needsHuman('dynadot_listing_incomplete', sprintf(
                'Dynadot\'s account listing stopped after %d domains, so the rest would have looked missing. Nothing was compared.',
                count($rows),
            ));
        }

        $found = [];
        $missing = [];

        foreach ($domains as $domain) {
            $name = mb_strtolower($domain);
            $row = $rows[$name] ?? null;

            if ($row === null) {
                $missing[] = $name;

                continue;
            }

            $info = $this->describe($row, $name);
            $renewOption = is_string($row['RenewOption'] ?? null) ? mb_strtolower($row['RenewOption']) : null;
            $fields = [DriftField::Expiry, DriftField::Status, DriftField::Lock];

            if ($info->hidden !== null) {
                $fields[] = DriftField::Privacy;
            }

            if ($this->nameserversOf($row) !== null) {
                $fields[] = DriftField::Nameservers;
            }

            if ($renewOption !== null) {
                $fields[] = DriftField::AutoRenew;
            }

            $found[$name] = new DomainSnapshot(
                $info,
                $fields,
                $renewOption === null ? null : str_contains($renewOption, 'auto'),
            );
        }

        return new RegistrySnapshot($found, $missing, [], [], array_keys($rows));
    }

    /**
     * Every domain in the account, by name, a page at a time, and whether the listing reached its end (it stops after
     * a hundred pages).
     *
     * @return array{0: array<string, array<array-key, mixed>>, 1: bool}
     */
    private function accountRows(): array
    {
        $size = config()->integer('northname.dynadot.page_size');
        $rows = [];
        $page = 0;

        do {
            $payload = $this->api->call('list_domain', [
                'count_per_page' => (string) $size,
                'page_index' => (string) $page,
            ]);
            $pageRows = $this->rows($payload, 'MainDomains');

            foreach ($pageRows as $row) {
                if (is_array($row) && is_string($row['Name'] ?? null) && $row['Name'] !== '') {
                    $rows[mb_strtolower($row['Name'])] = $row;
                }
            }

            $page++;
        } while (count($pageRows) === $size && $page < 100);

        return [$rows, count($pageRows) < $size];
    }

    /**
     * A domain as `domain_info` or `list_domain` describes it.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function describe(array $row, string $domain): DomainInfo
    {
        return new DomainInfo(
            domain: mb_strtolower((string) ($row['Name'] ?? $domain)),
            registryId: null,
            createdAt: $this->time($row['Registration'] ?? null),
            expiresAt: $this->time($row['Expiration'] ?? null),
            nameservers: $this->nameserversOf($row) ?? [],
            transferLocked: isset($row['Locked']) ? mb_strtolower((string) $row['Locked']) === 'yes' : null,
            statuses: [mb_strtolower((string) ($row['Status'] ?? 'unknown'))],
            hidden: match (mb_strtolower(trim((string) ($row['Privacy'] ?? '')))) {
                'full' => true,
                // "Partial" keeps the name in the public record.
                'partial', 'none' => false,
                default => null,
            },
        );
    }

    /**
     * The nameservers a domain uses, or null when the answer doesn't say. Dynadot's parking, forwarding and hosting
     * run on its own nameservers, which it doesn't list: none of the customer's.
     *
     * @param  array<array-key, mixed>  $row
     * @return list<Nameserver>|null
     */
    private function nameserversOf(array $row): ?array
    {
        $settings = $row['NameServerSettings'] ?? null;

        if (! is_array($settings)) {
            return null;
        }

        if (! array_key_exists('NameServers', $settings)) {
            // A "Name Servers" setting without its list says nothing about which ones.
            return mb_strtolower(trim((string) ($settings['Type'] ?? ''))) === 'name servers' ? null : [];
        }

        $nameservers = [];

        foreach ($this->rows($settings, 'NameServers') as $entry) {
            $host = is_array($entry) ? ($entry['ServerName'] ?? null) : $entry;

            if (is_string($host) && $host !== '') {
                $nameservers[] = new Nameserver($host);
            }
        }

        return $nameservers;
    }

    /**
     * A transfer with no order left: the domain is either in the account (done) or it never arrived (cancelled).
     */
    private function settled(string $domain, ?string $orderId = null): TransferInfo
    {
        try {
            $info = $this->info($domain);
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return new TransferInfo($domain, TransferState::Cancelled, null, $orderId);
            }

            throw $error;
        }

        return new TransferInfo($domain, TransferState::Completed, $info->expiresAt, $orderId);
    }

    private function inAccount(string $domain): bool
    {
        try {
            $this->info($domain);
        } catch (RegistryError $error) {
            if ($error->isNotFound()) {
                return false;
            }

            throw $error;
        }

        return true;
    }

    private function completed(string $domain, ?string $orderId): TransferInfo
    {
        try {
            $expires = $this->info($domain)->expiresAt;
        } catch (RegistryError) {
            $expires = null; // Approved but not visible yet; the next poll fills in the expiry date.
        }

        return new TransferInfo($domain, TransferState::Completed, $expires, $orderId);
    }

    /**
     * Dynadot says so inside the price text: "... and Domain is not a Premium Domain".
     */
    private function isPremium(string $price): bool
    {
        $text = mb_strtolower($price);

        return str_contains($text, 'premium domain') && ! str_contains($text, 'not a premium domain');
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<mixed>
     */
    private function rows(array $payload, string $key): array
    {
        $rows = $payload[$key] ?? [];

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Dynadot sends times as Unix milliseconds, sometimes as a string.
     */
    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        return CarbonImmutable::createFromTimestampMs((int) $value);
    }
}
