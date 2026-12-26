<?php

namespace App\Registry;

use App\Registry\Data\Availability;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\RegistrySnapshot;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferRequest;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One registry (Traficom EPP, the .ax manual queue, Dynadot). Adapters are installed through BackendManager.
 *
 * Rules for every implementation:
 * - Domain names are ASCII (punycode), lowercase, without a trailing dot.
 * - Every failure is a RegistryError with the right kind; nothing else may escape.
 * - `info()` throws OBJECT_NOT_FOUND when the domain is not in this registrar account. The pipeline relies on
 *   that to check whether an earlier attempt already went through before it repeats a register, renew or transfer.
 * - Never put credentials or auth codes into error messages or logs.
 *
 * Only the pipeline (App\Registry\Pipeline) calls these methods, except `check()` for the storefront search.
 */
interface RegistryBackend
{
    /**
     * @param  list<string>  $domains
     * @return array<string, Availability> Keyed by domain name
     */
    public function check(array $domains): array;

    public function register(RegisterRequest $request): DomainInfo;

    /**
     * @param  CarbonImmutable  $currentExpiry  Expiry the renewal starts from; a stale value must be refused, so a
     *                                          repeated renewal can't add a second period
     */
    public function renew(string $domain, int $years, CarbonImmutable $currentExpiry): DomainInfo;

    /**
     * Brings a domain back from redemption, renewed for a year from the expiry it had (P42). Registries without a
     * redemption period, or whose API can't do it, say so with a RegistryError instead.
     *
     * @param  CarbonImmutable  $currentExpiry  The expiry the domain had when it lapsed; a restore that already went
     *                                          through moves it on, so a repeated restore is recognised
     */
    public function restore(string $domain, CarbonImmutable $currentExpiry): DomainInfo;

    public function transfer(TransferRequest $request): TransferInfo;

    public function transferStatus(string $domain): TransferInfo;

    public function info(string $domain): DomainInfo;

    /**
     * @param  list<Nameserver>  $nameservers
     */
    public function setNameservers(string $domain, array $nameservers): void;

    /**
     * The details of the holder the domain has. Somebody else is a change of holder (changeHolder()).
     */
    public function setContacts(string $domain, ContactSet $contacts): void;

    /**
     * Makes another person or organisation the holder (P66). Asking again for a change that is already made is not an
     * error. A registry that wants the present holder's consent sends them a key and answers KeySent; the change is then
     * asked for again with that key, and a wrong one is HOLDER_KEY_INVALID.
     */
    public function changeHolder(string $domain, ContactSet $contacts, #[SensitiveParameter] ?string $key = null): HolderChangeState;

    /**
     * Adding a DS record that already exists is not an error.
     */
    public function addDs(string $domain, DsData $ds): void;

    /**
     * Removing a DS record that doesn't exist is not an error.
     */
    public function removeDs(string $domain, DsData $ds): void;

    public function setLock(string $domain, bool $locked): void;

    /**
     * The transfer auth code. Secret: store it only in the encrypted `domains.auth_code`.
     */
    public function authCode(string $domain): string;

    /**
     * @return list<DomainInfo>
     */
    public function listDomains(): array;

    /**
     * What the registry says about these domains of ours, for reconciliation (P43). Reads only. Asks about at least
     * one domain, and about no new one once the deadline has passed (the rest come back `unreached`). A name the
     * registry can't answer for is `unreadable`, never `missing`; a failure that says nothing about any domain (the
     * registry or node is down) is thrown.
     *
     * @param  list<string>  $domains
     * @param  float  $deadline  microtime(true) after which no new domain is asked about
     */
    public function snapshot(array $domains, float $deadline): RegistrySnapshot;
}
