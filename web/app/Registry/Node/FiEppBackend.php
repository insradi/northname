<?php

namespace App\Registry\Node;

use App\Enums\DriftField;
use App\Health\Dns\DnsLookup;
use App\Node\NodeDispatcher;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DomainSnapshot;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\RegistrySnapshot;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferRequest;
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use SensitiveParameter;

/**
 * Traficom EPP (.fi). This server never talks to Traficom: every command is a job for the EPP worker on node
 * (Katakri separation), run through NodeDispatcher.
 */
class FiEppBackend implements RegistryBackend
{
    private const CHECK_CACHE_SECONDS = 60;

    public function __construct(
        private readonly NodeDispatcher $node,
        private readonly DnsLookup $dns,
    ) {}

    public function check(array $domains): array
    {
        $results = [];
        $missing = [];

        foreach ($domains as $domain) {
            $name = strtolower(rtrim(trim($domain), '.'));
            $cached = Cache::get($this->checkKey($name));

            if (is_array($cached) && is_bool($cached['available'] ?? null)) {
                $results[$name] = new Availability($name, $cached['available'], ($cached['premium'] ?? false) === true, is_string($cached['reason'] ?? null) ? $cached['reason'] : null);
            } else {
                $missing[] = $name;
            }
        }

        if ($missing !== []) {
            $wire = $this->node->call(
                'domain.check',
                ['domains' => $missing],
                implode(', ', array_slice($missing, 0, 5)),
                config()->integer('northname.node_api.check_timeout_seconds'),
                priority: 10,
            );

            foreach (NodeWire::availability($wire) as $name => $availability) {
                Cache::put($this->checkKey($name), $availability->toSummary(), self::CHECK_CACHE_SECONDS);
                $results[$name] = $availability;
            }
        }

        return $results;
    }

    public function register(RegisterRequest $request): DomainInfo
    {
        $result = $this->call('domain.create', $request->domain, [
            'domain' => $request->domain,
            'years' => $request->years,
            'contacts' => NodeWire::contacts($request->contacts),
            'nameservers' => NodeWire::nameservers($request->nameservers),
        ]);
        NodeWire::storeContactHandles($result);
        $info = NodeWire::domainInfo($result);
        Cache::forget($this->checkKey($request->domain));

        return $info;
    }

    public function renew(string $domain, int $years, CarbonImmutable $currentExpiry): DomainInfo
    {
        return NodeWire::domainInfo($this->call('domain.renew', $domain, [
            'domain' => $domain,
            'years' => $years,
            'current_expiry' => $currentExpiry->toDateString(),
        ]));
    }

    /**
     * .fi has no redemption period (Act 917/2014 § 169): an expired domain is renewed during the month after it
     * expires, and after that anyone may register it.
     */
    public function restore(string $domain, CarbonImmutable $currentExpiry): DomainInfo
    {
        throw RegistryError::permanent(RegistryError::NOT_SUPPORTED, "{$domain}: .fi has no redemption period, so there is nothing to restore. An expired .fi domain is renewed in the month after it expires.");
    }

    public function transfer(TransferRequest $request): TransferInfo
    {
        $info = NodeWire::transferInfo($this->call('domain.transfer', $request->domain, [
            'domain' => $request->domain,
            'auth_code' => $request->authCode,
            'years' => $request->years,
            'contacts' => $request->contacts === null ? null : NodeWire::contacts($request->contacts),
            // Traficom doesn't say whether they survive a change of registrar, so the worker looks, and puts them back.
            'nameservers' => NodeWire::nameservers($this->nameserversInUse($request->domain)),
        ]));
        Cache::forget($this->checkKey($request->domain));

        return $info;
    }

    /**
     * The nameservers a domain has in the DNS right now. The registry shows them to its present registrar only. None when
     * they can't be learned: then the transfer goes ahead without them.
     *
     * @return list<Nameserver>
     */
    private function nameserversInUse(string $domain): array
    {
        $nameservers = [];

        foreach ($this->dns->resolve($domain, 'NS')->data('NS') as $host) {
            $host = strtolower(rtrim($host, '.'));
            $addresses = [];

            if (str_ends_with($host, '.'.$domain)) {
                // One inside the domain itself can't be found without its addresses.
                $addresses = [...$this->dns->resolve($host, 'A')->data('A'), ...$this->dns->resolve($host, 'AAAA')->data('AAAA')];

                if ($addresses === []) {
                    return [];
                }
            }

            $nameservers[] = new Nameserver($host, $addresses);
        }

        return $nameservers;
    }

    public function transferStatus(string $domain): TransferInfo
    {
        return NodeWire::transferInfo($this->call('domain.transfer_status', $domain, ['domain' => $domain]));
    }

    public function info(string $domain): DomainInfo
    {
        return NodeWire::domainInfo($this->call('domain.info', $domain, ['domain' => $domain]));
    }

    public function setNameservers(string $domain, array $nameservers): void
    {
        $this->call('domain.update_nameservers', $domain, ['domain' => $domain, 'nameservers' => NodeWire::nameservers($nameservers)]);
    }

    public function setContacts(string $domain, ContactSet $contacts): void
    {
        NodeWire::storeContactHandles($this->call('domain.update_contacts', $domain, ['domain' => $domain, 'contacts' => NodeWire::contacts($contacts)]));
    }

    /**
     * Traficom wants a key when the business ID or the kind of holder changes, and emails it to the holder it has. The
     * same person or organisation with a new record needs none.
     */
    public function changeHolder(string $domain, ContactSet $contacts, #[SensitiveParameter] ?string $key = null): HolderChangeState
    {
        $result = $this->call('domain.change_holder', $domain, ['domain' => $domain, 'contacts' => NodeWire::contacts($contacts), 'holder_key' => $key]);
        NodeWire::storeContactHandles($result);

        return NodeWire::holderChange($result);
    }

    public function addDs(string $domain, DsData $ds): void
    {
        $this->call('domain.add_ds', $domain, ['domain' => $domain, 'ds' => $ds->toArray()]);
    }

    public function removeDs(string $domain, DsData $ds): void
    {
        $this->call('domain.remove_ds', $domain, ['domain' => $domain, 'ds' => $ds->toArray()]);
    }

    public function setLock(string $domain, bool $locked): void
    {
        $this->call('domain.set_lock', $domain, ['domain' => $domain, 'locked' => $locked]);
    }

    public function authCode(string $domain): string
    {
        $code = $this->call('domain.auth_code', $domain, ['domain' => $domain])['auth_code'] ?? null;

        if (! is_string($code) || $code === '') {
            throw RegistryError::needsHuman('node_bad_result', "The EPP worker on node returned no auth code for {$domain}.");
        }

        return $code;
    }

    /**
     * Reconciliation (P43). Traficom can't list a registrar's domains, so each is asked with `domain.info` through node,
     * with a shorter wait than orders get: a slow answer makes the domain unreadable, not the job late. The worker's
     * pace (25 messages a minute) sets how many one run gets through; the rest are `unreached`, for the next job. When
     * node itself isn't ready, nothing can be learned about any domain, so that is thrown.
     */
    public function snapshot(array $domains, float $deadline): RegistrySnapshot
    {
        $found = [];
        $missing = [];
        $unreadable = [];
        $unreached = [];

        foreach ($domains as $index => $domain) {
            if ($index > 0 && microtime(true) >= $deadline) {
                $unreached = array_slice($domains, $index);

                break;
            }

            try {
                $info = NodeWire::domainInfo($this->node->call('domain.info', ['domain' => $domain], $domain, config()->integer('northname.reconciliation.node_timeout_seconds')));
            } catch (RegistryError $error) {
                if ($error->isNotFound()) {
                    $missing[] = $domain;

                    continue;
                }

                if (in_array($error->errorCode, [NodeDispatcher::NODE_OFFLINE, NodeDispatcher::EPP_NOT_CONNECTED, NodeDispatcher::ENVIRONMENT_MISMATCH], true)) {
                    throw $error;
                }

                $unreadable[$domain] = $error->getMessage();

                continue;
            }

            $found[$domain] = new DomainSnapshot(
                $info,
                // A .fi domain has no transfer lock of its own (it moves with a transfer key), so the lock isn't compared.
                [DriftField::Expiry, DriftField::Status, DriftField::Nameservers, DriftField::Ds, DriftField::AutoRenew],
                // The worker reports Traficom's own autorenew as a status (EPP_interface.pdf §3.6).
                in_array('autoRenew', $info->statuses, true),
            );
        }

        return new RegistrySnapshot($found, $missing, $unreadable, $unreached);
    }

    public function listDomains(): array
    {
        $domains = [];

        foreach ((array) ($this->call('domain.list', null, [])['domains'] ?? []) as $domain) {
            $domains[] = NodeWire::domainInfo($domain);
        }

        return $domains;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function call(string $command, ?string $reference, array $payload): array
    {
        return $this->node->call($command, $payload, $reference, config()->integer('northname.node_api.operation_timeout_seconds'));
    }

    private function checkKey(string $domain): string
    {
        return 'fi-epp-check:'.strtolower($domain);
    }
}
