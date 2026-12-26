<?php

namespace Northname\EppWorker\Epp\Commands;

use Northname\EppWorker\Epp\RegistryTime;
use Northname\EppWorker\Epp\Response;
use Northname\EppWorker\Epp\ResultCodes;
use Northname\EppWorker\Epp\Session;
use Northname\EppWorker\Epp\Xml;
use Northname\EppWorker\JobFailure;
use Northname\EppWorker\Payload;

/**
 * .fi domains at Traficom (EPP_interface.pdf §4), shaped by what the test registry actually did on 2026-09-16:
 *
 * - One kind of change per <domain:update>: nameservers, DS records, registrant and transfer key each go separately.
 * - Nameservers don't have to exist as host objects; a nameserver inside the domain itself needs its addresses (glue).
 * - Adding a DS record that is already there is an error (2004), removing one that isn't there is not.
 * - A renewal with a stale <domain:curExpDate> is refused (2306), so a repeated renewal can't add a second period.
 * - There is no transfer query and no clientTransferProhibited status. A .fi domain can only move with a transfer key
 *   its registrar sets, so "locked" means "has no transfer key".
 * - Transfers complete at once. A domain this account doesn't sponsor answers 2303, or a stripped record.
 * - Another holder needs a key of its own, which Traficom emails to the holder it has (§7.3); neither the registrar nor
 *   this worker ever sees it until the holder passes it on.
 */
final class Domains
{
    private const INF = '/epp:epp/epp:response/epp:resData/domain:infData';

    /** How a registry says that the key for a change of holder is not the right one. */
    private const HOLDER_KEY_REFUSED = [2003, 2004, 2005, 2201, 2202, 2305, 2306];

    public function __construct(
        private readonly Session $session,
        private readonly Contacts $contacts,
    ) {}

    /**
     * @return array<string, mixed> commands.schema.json#/$defs/domain_info
     */
    public function info(string $domain): array
    {
        return $this->domainInfo($this->infoResponse($domain), $domain);
    }

    /**
     * @return array<string, mixed> domain_info plus contact_handles
     */
    public function create(Payload $payload): array
    {
        $domain = $payload->domain();
        $years = $payload->years();
        $nameservers = $payload->nameservers();
        $registrant = $this->contacts->registrant($payload->registrant());

        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<create><domain:create xmlns:domain="'.Xml::NS_DOMAIN.'">'
            .'<domain:name>'.Xml::escape($domain).'</domain:name>'
            .'<domain:period unit="y">'.$years.'</domain:period>'
            .$this->nameserversXml($domain, $nameservers)
            .'<domain:registrant>'.Xml::escape($registrant['handle']).'</domain:registrant>'
            .'</domain:create></create>',
            $transactionId,
        ), 'domain:create');

        if ($response->code() === 2302) {
            throw JobFailure::permanent('domain_not_available', "{$domain} is already registered at Traficom.");
        }

        if (in_array($response->code(), [2004, 2005], true) && str_contains(strtolower($response->message()), 'domain name')) {
            throw JobFailure::permanent('invalid_domain_name', "Traficom does not accept {$domain} as a domain name: ".$response->message());
        }

        if (! $response->succeeded()) {
            throw ResultCodes::failure($response, 'domain:create');
        }

        $created = '/epp:epp/epp:response/epp:resData/domain:creData';

        return [
            'domain' => $domain,
            'registry_id' => null,
            'created_at' => RegistryTime::wire($response->text($created.'/domain:crDate')),
            'expires_at' => RegistryTime::wire($response->text($created.'/domain:exDate')),
            'nameservers' => $nameservers,
            // A new .fi domain has no transfer key, so it can't be transferred away.
            'transfer_locked' => true,
            'ds_records' => [],
            'statuses' => ['Granted'],
            'contact_handles' => [$registrant],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function renew(string $domain, int $years, string $currentExpiry): array
    {
        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<renew><domain:renew xmlns:domain="'.Xml::NS_DOMAIN.'">'
            .'<domain:name>'.Xml::escape($domain).'</domain:name>'
            .'<domain:curExpDate>'.$currentExpiry.'</domain:curExpDate>'
            .'<domain:period unit="y">'.$years.'</domain:period>'
            .'</domain:renew></renew>',
            $transactionId,
        ), 'domain:renew');

        if ($response->code() === 2306) {
            throw JobFailure::needsHuman('expiry_mismatch', "Traficom has a different expiry date for {$domain} than {$currentExpiry}, so it refused the renewal. Sync the domain to see its real expiry before renewing again. ".$response->message());
        }

        $this->ensureSucceeded($response, $domain, 'domain:renew');

        return $this->info($domain);
    }

    /**
     * The nameservers are those the domain had a moment ago. Traficom's document leaves open whether they survive a change
     * of registrar, so they are put back if the registry has none left: without them the website and the email stop.
     *
     * @param  list<array{hostname: string, addresses: list<string>}>  $nameservers
     * @return array{domain: string, state: string, expires_at: string|null, registry_id: null}
     */
    public function transfer(string $domain, string $authCode, array $nameservers = []): array
    {
        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<transfer op="request"><domain:transfer xmlns:domain="'.Xml::NS_DOMAIN.'">'
            .'<domain:name>'.Xml::escape($domain).'</domain:name>'
            .'<domain:authInfo><domain:pw>'.Xml::escape($authCode).'</domain:pw></domain:authInfo>'
            .'</domain:transfer></transfer>',
            $transactionId,
        ), 'domain:transfer');

        if (in_array($response->code(), [2201, 2202, 2305], true)) {
            throw JobFailure::permanent('auth_code_invalid', "Traficom refused the transfer of {$domain}: the transfer key is wrong or has expired, the domain has a registry lock, or it is already with Northname.");
        }

        $this->ensureSucceeded($response, $domain, 'domain:transfer');

        $status = strtolower(trim($response->text('/epp:epp/epp:response/epp:resData/*[local-name()="trnData"]/*[local-name()="trStatus"]')));
        $state = match (true) {
            str_contains($status, 'pending') => 'pending',
            str_contains($status, 'reject') => 'rejected',
            str_contains($status, 'cancel') => 'cancelled',
            default => 'completed',
        };

        $expiresAt = null;

        if ($state === 'completed') {
            $info = $this->domainInfo($this->infoResponse($domain), $domain);
            $expiresAt = $info['expires_at'];

            if ($info['nameservers'] === [] && $nameservers !== []) {
                try {
                    $this->updateNameservers($domain, $nameservers);
                } catch (JobFailure) {
                    // The transfer itself is through, and that is what this job answers for. Server reads the domain next
                    // and sees that it has no nameservers.
                }
            }
        }

        return [
            'domain' => $domain,
            'state' => $state,
            'expires_at' => $expiresAt,
            'registry_id' => null,
        ];
    }

    /**
     * Traficom has no transfer query. Transfers complete at once, so the domain is either ours now or it isn't coming.
     *
     * @return array{domain: string, state: string, expires_at: mixed, registry_id: null}
     */
    public function transferStatus(string $domain): array
    {
        try {
            $info = $this->info($domain);
        } catch (JobFailure $failure) {
            if ($failure->errorCode === 'object_not_found') {
                return ['domain' => $domain, 'state' => 'cancelled', 'expires_at' => null, 'registry_id' => null];
            }

            throw $failure;
        }

        return ['domain' => $domain, 'state' => 'completed', 'expires_at' => $info['expires_at'], 'registry_id' => null];
    }

    /**
     * Brings the nameservers to exactly the list given, in one update, and keeps glue addresses of nameservers inside
     * the domain up to date.
     *
     * @param  list<array{hostname: string, addresses: list<string>}>  $wanted
     */
    public function updateNameservers(string $domain, array $wanted): void
    {
        $current = array_map(fn (array $ns): string => $ns['hostname'], $this->domainInfo($this->infoResponse($domain), $domain)['nameservers']);
        $wantedNames = array_map(fn (array $ns): string => $ns['hostname'], $wanted);

        foreach ($wanted as $nameserver) {
            if (in_array($nameserver['hostname'], $current, true) && $this->insideDomain($nameserver['hostname'], $domain) && $nameserver['addresses'] !== []) {
                $this->syncGlue($nameserver['hostname'], $nameserver['addresses']);
            }
        }

        $add = array_values(array_filter($wanted, fn (array $ns): bool => ! in_array($ns['hostname'], $current, true)));
        $remove = array_values(array_diff($current, $wantedNames));

        if ($add === [] && $remove === []) {
            return;
        }

        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<update><domain:update xmlns:domain="'.Xml::NS_DOMAIN.'">'
            .'<domain:name>'.Xml::escape($domain).'</domain:name>'
            .($add === [] ? '' : '<domain:add>'.$this->nameserversXml($domain, $add).'</domain:add>')
            .($remove === [] ? '' : '<domain:rem><domain:ns>'.implode('', array_map(fn (string $host): string => '<domain:hostObj>'.Xml::escape($host).'</domain:hostObj>', $remove)).'</domain:ns></domain:rem>')
            .'</domain:update></update>',
            $transactionId,
        ), 'domain:update nameservers');

        $this->ensureSucceeded($response, $domain, 'domain:update');
    }

    /**
     * @return array{contact_handles: list<array{contact_id: int, handle: string}>}
     */
    public function updateContacts(string $domain, Payload $payload): array
    {
        $registrant = $this->contacts->registrant($payload->registrant());
        $response = $this->setRegistrant($domain, $registrant['handle']);

        if ($response !== null) {
            if ($this->wantsHolderKey($response)) {
                throw JobFailure::needsHuman('registrant_change_needs_key', "At Traficom {$domain} has a holder with another business ID or of another kind. That is a change of holder, which needs the key Traficom emails to the holder it has; the contact record itself is up to date.");
            }

            $this->ensureSucceeded($response, $domain, 'domain:update');
        }

        return ['contact_handles' => [$registrant]];
    }

    /**
     * Makes another contact the holder (§7.3). When the business ID or the kind of holder changes, Traficom wants a key:
     * asked without one, it emails a new key to the holder it has, and the job says so. A change that is already made is
     * not made again.
     *
     * @return array{state: 'done'|'key_sent', contact_handles: list<array{contact_id: int, handle: string}>}
     */
    public function changeHolder(string $domain, Payload $payload): array
    {
        $key = $payload->optionalSecret('holder_key');
        $registrant = $this->contacts->registrant($payload->registrant());
        $response = $this->setRegistrant($domain, $registrant['handle'], $key);

        if ($response !== null && $key === null && $this->wantsHolderKey($response)) {
            $this->ensureSucceeded($this->session->command(fn (string $transactionId): string => Xml::command(
                '<update><domain:update xmlns:domain="'.Xml::NS_DOMAIN.'">'
                .'<domain:name>'.Xml::escape($domain).'</domain:name>'
                .'<domain:chg><domain:authInfo><domain:pwregistranttransfer>new</domain:pwregistranttransfer></domain:authInfo></domain:chg>'
                .'</domain:update></update>',
                $transactionId,
            ), 'domain:update ask for holder key'), $domain, 'domain:update');

            return ['state' => 'key_sent', 'contact_handles' => [$registrant]];
        }

        if ($response !== null) {
            if ($key !== null && in_array($response->code(), self::HOLDER_KEY_REFUSED, true)) {
                throw JobFailure::permanent('holder_key_invalid', "Traficom did not accept the holder transfer key for {$domain}: it is wrong, older than a month, or a newer one has been asked for.");
            }

            $this->ensureSucceeded($response, $domain, 'domain:update');
        }

        return ['state' => 'done', 'contact_handles' => [$registrant]];
    }

    /**
     * Null when the domain has this holder already.
     */
    private function setRegistrant(string $domain, string $handle, ?string $key = null): ?Response
    {
        $current = trim($this->infoResponse($domain)->text(self::INF.'/domain:registrant'));

        if (strcasecmp($current, $handle) === 0) {
            return null;
        }

        return $this->session->command(fn (string $transactionId): string => Xml::command(
            '<update><domain:update xmlns:domain="'.Xml::NS_DOMAIN.'">'
            .'<domain:name>'.Xml::escape($domain).'</domain:name>'
            .'<domain:chg><domain:registrant>'.Xml::escape($handle).'</domain:registrant>'
            .($key === null ? '' : '<domain:authInfo><domain:pwregistranttransfer>'.Xml::escape($key).'</domain:pwregistranttransfer></domain:authInfo>')
            .'</domain:chg>'
            .'</domain:update></update>',
            $transactionId,
        ), 'domain:update registrant');
    }

    private function wantsHolderKey(Response $response): bool
    {
        return $response->code() === 2003 && str_contains(strtolower($response->message()), 'transferkey');
    }

    /**
     * @param  array{key_tag: int, algorithm: int, digest_type: int, digest: string}  $ds
     */
    public function addDs(string $domain, array $ds): void
    {
        foreach ($this->domainInfo($this->infoResponse($domain), $domain)['ds_records'] as $existing) {
            if ($existing === $ds) {
                return;
            }
        }

        $response = $this->session->command(fn (string $transactionId): string => $this->dsUpdate($domain, 'add', $ds, $transactionId), 'domain:update DS add');

        // 2004 is Traficom's answer to a duplicate: someone added the same record in the meantime.
        if ($response->code() !== 2004) {
            $this->ensureSucceeded($response, $domain, 'domain:update');
        }
    }

    /**
     * @param  array{key_tag: int, algorithm: int, digest_type: int, digest: string}  $ds
     */
    public function removeDs(string $domain, array $ds): void
    {
        $response = $this->session->command(fn (string $transactionId): string => $this->dsUpdate($domain, 'rem', $ds, $transactionId), 'domain:update DS remove');

        $this->ensureSucceeded($response, $domain, 'domain:update');
    }

    /**
     * Locked: remove the transfer key if there is one. Unlocked: nothing to do at the registry; a key is set when the
     * customer asks for one (authCode()).
     */
    public function setLock(string $domain, bool $locked): void
    {
        $key = trim($this->infoResponse($domain)->text(self::INF.'/domain:authInfo/domain:pw'));

        if (! $locked || $key === '') {
            return;
        }

        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<update><domain:update xmlns:domain="'.Xml::NS_DOMAIN.'">'
            .'<domain:name>'.Xml::escape($domain).'</domain:name>'
            .'<domain:rem><domain:authInfo><domain:pw>'.Xml::escape($key).'</domain:pw></domain:authInfo></domain:rem>'
            .'</domain:update></update>',
            $transactionId,
        ), 'domain:update remove transfer key');

        $this->ensureSucceeded($response, $domain, 'domain:update');
    }

    /**
     * Sets a fresh transfer key (valid one month at Traficom) and returns it.
     *
     * @return array{auth_code: string}
     */
    public function authCode(string $domain): array
    {
        $key = self::transferKey();

        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<update><domain:update xmlns:domain="'.Xml::NS_DOMAIN.'">'
            .'<domain:name>'.Xml::escape($domain).'</domain:name>'
            .'<domain:chg><domain:authInfo><domain:pw>'.Xml::escape($key).'</domain:pw></domain:authInfo></domain:chg>'
            .'</domain:update></update>',
            $transactionId,
        ), 'domain:update set transfer key');

        $this->ensureSucceeded($response, $domain, 'domain:update');

        return ['auth_code' => $key];
    }

    /**
     * Traficom's rules: 8–64 characters with a lower-case letter, a capital, a digit and a special character.
     * Look-alike characters and quotes are left out, because people type these keys.
     */
    public static function transferKey(): string
    {
        $sets = ['abcdefghijkmnopqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '!#%()*+-.:=@_'];
        $all = implode('', $sets);
        $characters = [];

        foreach ($sets as $set) {
            $characters[] = $set[random_int(0, strlen($set) - 1)];
        }

        while (count($characters) < 20) {
            $characters[] = $all[random_int(0, strlen($all) - 1)];
        }

        for ($i = count($characters) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$characters[$i], $characters[$j]] = [$characters[$j], $characters[$i]];
        }

        return implode('', $characters);
    }

    /**
     * @throws JobFailure permanent object_not_found when the domain isn't in this account
     */
    private function infoResponse(string $domain): Response
    {
        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<info><domain:info xmlns:domain="'.Xml::NS_DOMAIN.'"><domain:name hosts="all">'.Xml::escape($domain).'</domain:name></domain:info></info>',
            $transactionId,
        ), 'domain:info');

        $this->ensureSucceeded($response, $domain, 'domain:info');

        // Another registrar's domain comes back stripped: its name and sponsor, but no dates or registrant.
        if (trim($response->text(self::INF.'/domain:exDate')) === '') {
            throw JobFailure::permanent('object_not_found', "{$domain} is registered at Traficom, but not through Northname.");
        }

        return $response;
    }

    /**
     * @return array{domain: string, registry_id: null, created_at: string|null, expires_at: string|null, nameservers: list<array{hostname: string, addresses: list<string>}>, transfer_locked: bool, ds_records: list<array{key_tag: int, algorithm: int, digest_type: int, digest: string}>, statuses: list<string>}
     */
    private function domainInfo(Response $response, string $domain): array
    {
        $nameservers = [];

        foreach ($response->all(self::INF.'/domain:ns/domain:hostObj') as $host) {
            $nameservers[] = ['hostname' => strtolower(trim($host->textContent)), 'addresses' => []];
        }

        foreach ($response->all(self::INF.'/domain:ns/domain:hostAttr') as $attribute) {
            $addresses = [];

            foreach ($response->all('domain:hostAddr', $attribute) as $address) {
                $addresses[] = trim($address->textContent);
            }

            $nameservers[] = ['hostname' => strtolower(trim($response->text('domain:hostName', $attribute))), 'addresses' => $addresses];
        }

        $dsRecords = [];

        foreach ($response->all('/epp:epp/epp:response/epp:extension/secDNS:infData/secDNS:dsData') as $record) {
            $dsRecords[] = [
                'key_tag' => (int) $response->text('secDNS:keyTag', $record),
                'algorithm' => (int) $response->text('secDNS:alg', $record),
                'digest_type' => (int) $response->text('secDNS:digestType', $record),
                'digest' => strtolower(trim($response->text('secDNS:digest', $record))),
            ];
        }

        $statuses = [];

        foreach ($response->all(self::INF.'/domain:status') as $status) {
            $statuses[] = $status->getAttribute('s');
        }

        $registryLock = trim($response->text(self::INF.'/domain:registrylock')) === '1';

        if ($registryLock) {
            $statuses[] = 'registryLock';
        }

        if (trim($response->text(self::INF.'/domain:autorenew')) === '1') {
            $statuses[] = 'autoRenew';
        }

        return [
            'domain' => strtolower(trim($response->text(self::INF.'/domain:name'))) ?: $domain,
            'registry_id' => null,
            'created_at' => RegistryTime::wire($response->text(self::INF.'/domain:crDate')),
            'expires_at' => RegistryTime::wire($response->text(self::INF.'/domain:exDate')),
            'nameservers' => $nameservers,
            'transfer_locked' => $registryLock || trim($response->text(self::INF.'/domain:authInfo/domain:pw')) === '',
            'ds_records' => $dsRecords,
            'statuses' => array_values(array_filter($statuses, fn (string $status): bool => $status !== '')),
        ];
    }

    /**
     * @param  list<array{hostname: string, addresses: list<string>}>  $nameservers
     */
    private function nameserversXml(string $domain, array $nameservers): string
    {
        if ($nameservers === []) {
            return '';
        }

        $xml = '';

        foreach ($nameservers as $nameserver) {
            if (! $this->insideDomain($nameserver['hostname'], $domain)) {
                $xml .= '<domain:hostObj>'.Xml::escape($nameserver['hostname']).'</domain:hostObj>';

                continue;
            }

            if ($nameserver['addresses'] === []) {
                throw JobFailure::needsHuman('glue_required', "{$nameserver['hostname']} is inside {$domain}, so Traficom needs its IP addresses. Add them to the nameserver and retry.");
            }

            $xml .= '<domain:hostAttr><domain:hostName>'.Xml::escape($nameserver['hostname']).'</domain:hostName>'
                .implode('', array_map(fn (string $ip): string => '<domain:hostAddr ip="'.(str_contains($ip, ':') ? 'v6' : 'v4').'">'.Xml::escape($ip).'</domain:hostAddr>', $nameserver['addresses']))
                .'</domain:hostAttr>';
        }

        return '<domain:ns>'.$xml.'</domain:ns>';
    }

    /**
     * @param  list<string>  $wanted
     */
    private function syncGlue(string $host, array $wanted): void
    {
        $info = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<info><host:info xmlns:host="'.Xml::NS_HOST.'"><host:name>'.Xml::escape($host).'</host:name></host:info></info>',
            $transactionId,
        ), 'host:info');

        if (! $info->succeeded()) {
            return; // No host object to correct; the domain update below adds the addresses.
        }

        $current = array_map(fn ($node): string => strtolower(trim($node->textContent)), $info->all('/epp:epp/epp:response/epp:resData/host:infData/host:addr'));
        $wanted = array_map('strtolower', $wanted);
        $add = array_values(array_diff($wanted, $current));
        $remove = array_values(array_diff($current, $wanted));

        if ($add === [] && $remove === []) {
            return;
        }

        $addresses = fn (array $ips): string => implode('', array_map(fn (string $ip): string => '<host:addr ip="'.(str_contains($ip, ':') ? 'v6' : 'v4').'">'.Xml::escape($ip).'</host:addr>', $ips));

        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<update><host:update xmlns:host="'.Xml::NS_HOST.'"><host:name>'.Xml::escape($host).'</host:name>'
            .($add === [] ? '' : '<host:add>'.$addresses($add).'</host:add>')
            .($remove === [] ? '' : '<host:rem>'.$addresses($remove).'</host:rem>')
            .'</host:update></update>',
            $transactionId,
        ), 'host:update');

        if (! $response->succeeded()) {
            throw ResultCodes::failure($response, 'host:update');
        }
    }

    /**
     * @param  array{key_tag: int, algorithm: int, digest_type: int, digest: string}  $ds
     */
    private function dsUpdate(string $domain, string $operation, array $ds, string $transactionId): string
    {
        return Xml::command(
            '<update><domain:update xmlns:domain="'.Xml::NS_DOMAIN.'"><domain:name>'.Xml::escape($domain).'</domain:name></domain:update></update>'
            .'<extension><secDNS:update xmlns:secDNS="'.Xml::NS_SECDNS.'"><secDNS:'.$operation.'><secDNS:dsData>'
            .'<secDNS:keyTag>'.$ds['key_tag'].'</secDNS:keyTag>'
            .'<secDNS:alg>'.$ds['algorithm'].'</secDNS:alg>'
            .'<secDNS:digestType>'.$ds['digest_type'].'</secDNS:digestType>'
            .'<secDNS:digest>'.strtoupper($ds['digest']).'</secDNS:digest>'
            .'</secDNS:dsData></secDNS:'.$operation.'></secDNS:update></extension>',
            $transactionId,
        );
    }

    private function insideDomain(string $host, string $domain): bool
    {
        return str_ends_with($host, '.'.$domain);
    }

    /**
     * @throws JobFailure
     */
    private function ensureSucceeded(Response $response, string $domain, string $what): void
    {
        if ($response->code() === 2303) {
            throw JobFailure::permanent('object_not_found', "{$domain} is not registered through Northname at Traficom.");
        }

        if (! $response->succeeded()) {
            throw ResultCodes::failure($response, $what);
        }
    }
}
