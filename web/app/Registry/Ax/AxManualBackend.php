<?php

namespace App\Registry\Ax;

use App\Enums\DriftField;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DomainSnapshot;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\RegistrySnapshot;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferRequest;
use App\Registry\Data\TransferState;
use App\Registry\Pipeline\CurrentOperation;
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Åland's .ax registry. Northname is a registrar there, but the registry has no API: every change is made by hand
 * at portal.whois.ax. So each operation becomes a task for staff (AxTaskQueue) and waits for their result.
 *
 * The two things that can be asked without a person come from the public whois service: whether a name is free, and
 * what the registry says about a domain (expiry, nameservers, which registrar holds it).
 */
class AxManualBackend implements RegistryBackend
{
    public function __construct(
        private readonly AxTaskQueue $tasks,
        private readonly AxWhois $whois,
        private readonly CurrentOperation $current,
    ) {}

    public function check(array $domains): array
    {
        $deadline = microtime(true) + config()->integer('northname.ax.whois_budget_seconds');
        $results = [];

        foreach ($domains as $domain) {
            if ($results !== [] && microtime(true) >= $deadline) {
                break; // The rest stay unknown: the storefront shows "Try later" and asks again later.
            }

            try {
                $record = $this->whois->lookup($domain);
            } catch (RegistryError) {
                continue;
            }

            $results[$record->domain] = new Availability($record->domain, ! $record->registered);
        }

        return $results;
    }

    public function register(RegisterRequest $request): DomainInfo
    {
        $this->park();
    }

    public function renew(string $domain, int $years, CarbonImmutable $currentExpiry): DomainInfo
    {
        $this->park();
    }

    /**
     * .ax follows the same law as .fi and has no redemption period, but the manual queue can do whatever the portal
     * allows, so a restore is a task like any other.
     */
    public function restore(string $domain, CarbonImmutable $currentExpiry): DomainInfo
    {
        $this->park();
    }

    public function transfer(TransferRequest $request): TransferInfo
    {
        $this->park();
    }

    /**
     * Whois answers this one: once the domain is in our account, the transfer is through. No task, so the hourly
     * poller (registry:poll-transfers) can watch a transfer without filling the queue.
     */
    public function transferStatus(string $domain): TransferInfo
    {
        $record = $this->whois->lookup($domain);

        if ($record->isOurs()) {
            return new TransferInfo($domain, TransferState::Completed, $record->expiresAt);
        }

        return new TransferInfo($domain, TransferState::Pending);
    }

    public function info(string $domain): DomainInfo
    {
        $record = $this->whois->lookup($domain);

        if (! $record->isOurs()) {
            // Registered by another registrar, or free: either way it is not in our account, and the pipeline uses
            // that to decide whether an earlier attempt already went through.
            throw RegistryError::permanent(
                RegistryError::OBJECT_NOT_FOUND,
                $record->registered
                    ? "{$domain} is registered, but not through Northname (whois says ".($record->registrar ?? 'another registrar').')'
                    : "{$domain} is not registered.",
            );
        }

        return new DomainInfo(
            domain: $record->domain,
            registryId: null,
            createdAt: $record->createdAt,
            expiresAt: $record->expiresAt,
            nameservers: $record->nameservers,
            transferLocked: $record->registryLock,
            statuses: ['registered'],
        );
    }

    public function setNameservers(string $domain, array $nameservers): void
    {
        $this->park();
    }

    public function setContacts(string $domain, ContactSet $contacts): void
    {
        $this->park();
    }

    public function changeHolder(string $domain, ContactSet $contacts, #[SensitiveParameter] ?string $key = null): HolderChangeState
    {
        $this->park();
    }

    public function addDs(string $domain, DsData $ds): void
    {
        $this->park();
    }

    public function removeDs(string $domain, DsData $ds): void
    {
        $this->park();
    }

    public function setLock(string $domain, bool $locked): void
    {
        $this->park();
    }

    public function authCode(string $domain): string
    {
        $this->park();
    }

    /**
     * The registry has no list of our domains; the app's own records are the list. Reconciliation (P43) compares
     * them against whois one at a time.
     */
    public function listDomains(): array
    {
        return [];
    }

    /**
     * Reconciliation (P43) from whois.ax, one query a second: the expiry date, the nameservers, and whether the domain
     * is still held through Northname. A domain registered through another registrar, or not at all, is missing, with
     * what whois says kept for staff. Whois can't show DS records (.ax has no DNSSEC here), the holder or any renewal
     * setting.
     */
    public function snapshot(array $domains, float $deadline): RegistrySnapshot
    {
        $found = [];
        $missing = [];
        $unreadable = [];
        $unreached = [];
        $notes = [];

        foreach ($domains as $index => $domain) {
            if ($index > 0 && microtime(true) >= $deadline) {
                $unreached = array_slice($domains, $index);

                break;
            }

            try {
                $record = $this->whois->lookup($domain);
            } catch (RegistryError $error) {
                $unreadable[$domain] = $error->getMessage();

                continue;
            }

            if (! $record->isOurs()) {
                $missing[] = $domain;
                // Also what to check first when every .ax domain shows up here: northname.ax.registrar_name.
                $notes[$domain] = $record->registered
                    ? 'whois.ax names the registrar as '.($record->registrar ?? 'unknown')
                    : 'whois.ax says it is not registered';

                continue;
            }

            $found[$domain] = new DomainSnapshot(
                new DomainInfo(
                    domain: $record->domain,
                    registryId: null,
                    createdAt: $record->createdAt,
                    expiresAt: $record->expiresAt,
                    nameservers: $record->nameservers,
                    transferLocked: $record->registryLock,
                    statuses: ['registered'],
                ),
                [DriftField::Expiry, DriftField::Status, DriftField::Nameservers],
            );
        }

        return new RegistrySnapshot($found, $missing, $unreadable, $unreached, null, $notes);
    }

    private function park(): never
    {
        $this->tasks->park($this->current->get());
    }
}
