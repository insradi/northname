<?php

namespace App\Health;

use App\Demo\Demo;
use App\Enums\HealthSeverity;
use App\Health\Checks\DelegationCheck;
use App\Health\Checks\DnssecCheck;
use App\Health\Checks\ExpiryCheck;
use App\Health\Checks\HealthCheck;
use App\Health\Checks\MailCheck;
use App\Health\Checks\NameserverCheck;
use App\Health\Checks\TlsCheck;
use App\Health\Checks\WebCheck;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\Zones;
use App\Health\Tls\TlsProbe;
use App\Models\Domain;

/**
 * A domain's health check (P64): delegation, nameservers, DNSSEC, website, certificate, email records and expiry, in
 * that order, each check building on what the ones before found. First our own resolver is asked about the parent
 * zone: when that fails, nothing about the domain could be told apart from a fault on our side, so the run reports
 * that it couldn't check rather than guessing.
 */
class DomainHealth
{
    public function __construct(
        private readonly DnsLookup $dns,
        private readonly TlsProbe $tls,
        private readonly Zones $zones,
    ) {}

    public function check(Domain $domain): HealthReport
    {
        $ending = $domain->tld()->firstOrFail()->name;

        // The domains of a demo exist nowhere else, so the internet would only say that they don't (P76).
        if (Demo::on()) {
            return new HealthReport([
                Finding::of('check.demo', HealthSeverity::Unknown),
                ...(new ExpiryCheck)->run($this->context($domain, $ending, [])),
            ]);
        }

        $parent = $this->zones->ofEnding($ending) ?? $ending;
        $parentServers = $this->dns->resolve($parent, 'NS');
        $parents = HealthContext::hostSet($parentServers->data('NS', $parent));

        if (! $parentServers->reached() || $parents === []) {
            return new HealthReport([
                Finding::of('check.unavailable', HealthSeverity::Unknown),
                ...(new ExpiryCheck)->run($this->context($domain, $parent, [])),
            ]);
        }

        $context = $this->context($domain, $parent, $parents);
        $findings = [];

        foreach (self::checks() as $check) {
            array_push($findings, ...$check->run($context));
        }

        return new HealthReport($findings);
    }

    /**
     * @return list<HealthCheck>
     */
    public static function checks(): array
    {
        return [new DelegationCheck, new NameserverCheck, new DnssecCheck, new WebCheck, new TlsCheck, new MailCheck, new ExpiryCheck];
    }

    /**
     * @param  list<string>  $parents
     */
    private function context(Domain $domain, string $parent, array $parents): HealthContext
    {
        return new HealthContext(
            $domain,
            strtolower($domain->name),
            $parent,
            $parents,
            $this->dns,
            $this->tls,
            microtime(true) + config()->integer('northname.health.budget_seconds'),
        );
    }
}
