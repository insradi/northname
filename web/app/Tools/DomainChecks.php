<?php

namespace App\Tools;

use App\Enums\HealthSeverity;
use App\Health\Checks\DelegationCheck;
use App\Health\Checks\DnssecCheck;
use App\Health\Checks\MailCheck;
use App\Health\Checks\NameserverCheck;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\Zones;
use App\Health\Finding;
use App\Health\HealthContext;
use App\Health\HealthReport;
use App\Health\Tls\TlsProbe;

/**
 * Parts of the health check our customers' domains get every night (P64), for anybody's domain (P70).
 */
class DomainChecks
{
    public function __construct(
        private readonly DnsLookup $dns,
        private readonly TlsProbe $tls,
        private readonly Zones $zones,
    ) {}

    /**
     * Whether a domain's DNSSEC holds, from the zone above down to its own nameservers.
     */
    public function dnssec(string $name): CheckResult
    {
        $domain = $this->zones->of($name);

        // The zone of a name nobody has is the ending's.
        if ($domain !== null && (! str_contains($domain, '.') || $this->zones->isMissing($name))) {
            return new CheckResult($name);
        }

        $parent = $domain === null ? null : $this->zones->of(substr($domain, (int) strpos($domain, '.') + 1));
        // By address: strangers' nameservers may not lead us into our own network.
        $parents = $parent === null ? [] : array_merge(...array_map(fn (array $addresses): array => array_slice($addresses, 0, 1), array_values($this->zones->nameservers($parent, 4))));

        if ($domain === null || $parents === []) {
            return self::unknown($domain ?? $name);
        }

        $context = $this->context($domain, (string) $parent, $parents);
        $findings = [];

        foreach ([new DelegationCheck, new NameserverCheck, new DnssecCheck] as $check) {
            array_push($findings, ...$check->run($context));
        }

        return new CheckResult($domain, new HealthReport($findings), $context);
    }

    /**
     * Whether a domain's email records are right: its mail servers, SPF and DMARC. A name below a domain has records of its own.
     */
    public function email(string $domain): CheckResult
    {
        if ($this->zones->of($domain) === null) {
            return self::unknown($domain);
        }

        if ($this->zones->isMissing($domain)) {
            return new CheckResult($domain);
        }

        $context = $this->context($domain, '', []);
        $context->delegated = true;

        return new CheckResult($domain, new HealthReport((new MailCheck)->run($context)), $context);
    }

    /**
     * @param  list<string>  $parents
     */
    private function context(string $domain, string $parent, array $parents): HealthContext
    {
        return new HealthContext(null, $domain, $parent, $parents, $this->dns, $this->tls, microtime(true) + config()->integer('northname.tools.budget_seconds'));
    }

    private static function unknown(string $domain): CheckResult
    {
        return new CheckResult($domain, new HealthReport([Finding::of('check.unavailable', HealthSeverity::Unknown)]));
    }
}
