<?php

namespace App\Registry\Ax;

use App\Registry\Data\Nameserver;
use Carbon\CarbonImmutable;

/**
 * What whois.ax says about one name. `registered` false means the registry answered "Domain not found".
 *
 * A registered name looks like this (dots trimmed from the keys):
 *
 *   domain...: google.ax
 *   status...: Registered
 *   created..: 08.09.2016
 *   expires..: 08.09.2027
 *   available: 09.10.2027
 *   nserver..: kate.ns.cloudflare.com
 *   registrar: xTom GmbH
 */
final readonly class AxWhoisRecord
{
    /**
     * @param  list<Nameserver>  $nameservers
     * @param  CarbonImmutable|null  $availableAt  The day anyone may register it if nobody renews it
     */
    public function __construct(
        public string $domain,
        public bool $registered,
        public ?CarbonImmutable $createdAt = null,
        public ?CarbonImmutable $expiresAt = null,
        public array $nameservers = [],
        public ?string $registrar = null,
        public bool $registryLock = false,
        public ?CarbonImmutable $availableAt = null,
    ) {}

    /**
     * Whether the holder's registrar is us: whois is the only way to tell a domain in our account from one in
     * someone else's, and the pipeline needs that before it repeats a registration or a transfer.
     */
    public function isOurs(): bool
    {
        $ours = mb_strtolower(trim(config()->string('northname.ax.registrar_name')));

        return $this->registered && $ours !== '' && str_contains(mb_strtolower((string) $this->registrar), $ours);
    }
}
