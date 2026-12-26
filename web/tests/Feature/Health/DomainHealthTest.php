<?php

use App\Dns\DnsZones;
use App\Dns\Fake\FakeDnsProvider;
use App\Enums\DnssecValidation;
use App\Enums\DomainStatus;
use App\Enums\HealthSeverity;
use App\Enums\TlsState;
use App\Health\Dns\DigLookup;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\DnsRecordLine;
use App\Health\Dns\FakeDnsLookup;
use App\Health\DomainHealth;
use App\Health\Finding;
use App\Health\HealthChecks;
use App\Health\HealthReport;
use App\Health\HealthTexts;
use App\Health\Tls\FakeTlsProbe;
use App\Health\Tls\TlsProbe;
use App\Health\Tls\TlsResult;
use App\Jobs\CheckDomainHealth;
use App\Livewire\ClientArea\DomainHealthPanel;
use App\Models\Domain;
use App\Models\DomainHealthCheck;
use App\Registry\BackendManager;
use App\Registry\Data\DsData;
use Carbon\CarbonImmutable;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    fakeDns();
    Notification::fake();

    [$this->user, , $this->domain] = northnameDnsDomain($this->registry);
    $this->dns = new FakeDnsLookup;
    $this->tls = new FakeTlsProbe;
    app()->instance(DnsLookup::class, $this->dns);
    app()->instance(TlsProbe::class, $this->tls);
    healthyDomain($this->dns);
});

/**
 * The DNS of a domain in good health: delegated by the .com servers to ns1/ns2.northname.example, both answering over
 * IPv4 and IPv6 with the same serial, signed with a DS record at the registry that validates, a website on the domain
 * and www, and mail with SPF and DMARC.
 */
function healthyDomain(FakeDnsLookup $dns, string $name = 'oma-nimi.com'): void
{
    $key = FakeDnsProvider::keyFor($name);
    $dns->onResolver('com', 'NS', FakeDnsLookup::answer('com', ['NS' => ['a.gtld-servers.net.', 'b.gtld-servers.net.']], false));

    foreach (['a.gtld-servers.net', 'b.gtld-servers.net'] as $parent) {
        $dns->onServer($parent, $name, 'NS', FakeDnsLookup::answer($name, ['NS' => ['ns1.northname.example.', 'ns2.northname.example.']], false, 'authority'));
        $dns->onServer($parent, $name, 'DS', FakeDnsLookup::answer($name, ['DS' => [dsText($key->ds)]]));
    }

    foreach (healthNameservers() as $host => $addresses) {
        $dns->onResolver($host, 'A', FakeDnsLookup::answer($host, ['A' => [$addresses[0]]], false));
        $dns->onResolver($host, 'AAAA', FakeDnsLookup::answer($host, ['AAAA' => [$addresses[1]]], false));

        foreach ($addresses as $address) {
            nameserverAnswers($dns, $address, $name, '2026092801', ['ns1.northname.example.', 'ns2.northname.example.']);
            $dns->onServer($address, $name, 'DNSKEY', FakeDnsLookup::answer($name, ['DNSKEY' => [$key->dnskey->presentation()]]));
        }
    }

    $dns->validates($name, DnssecValidation::Secure);
    $dns->onResolver($name, 'A', FakeDnsLookup::answer($name, ['A' => ['93.184.216.34']], false));
    $dns->onResolver($name, 'AAAA', FakeDnsLookup::answer($name, ['AAAA' => ['2606:2800:220:1:248:1893:25c8:1946']], false));

    foreach (['A' => '93.184.216.34', 'AAAA' => '2606:2800:220:1:248:1893:25c8:1946'] as $type => $address) {
        $dns->onResolver("www.{$name}", $type, new DnsAnswer(DnsAnswer::NOERROR, false, [
            new DnsRecordLine("www.{$name}", 'CNAME', 300, "{$name}."),
            new DnsRecordLine($name, $type, 300, $address),
        ]));
    }

    $dns->onResolver($name, 'MX', FakeDnsLookup::answer($name, ['MX' => ["10 mail.{$name}."]], false));
    $dns->onResolver("mail.{$name}", 'A', FakeDnsLookup::answer("mail.{$name}", ['A' => ['93.184.216.35']], false));
    $dns->onResolver($name, 'TXT', FakeDnsLookup::answer($name, ['TXT' => ['"v=spf1 mx include:_spf.example.net -all"', '"google-site-verification=abc"']], false));
    $dns->onResolver('_spf.example.net', 'TXT', FakeDnsLookup::answer('_spf.example.net', ['TXT' => ['"v=spf1 ip4:192.0.2.0/24 -all"']], false));
    $dns->onResolver("_dmarc.{$name}", 'TXT', FakeDnsLookup::answer("_dmarc.{$name}", ['TXT' => ["\"v=DMARC1; p=reject; rua=mailto:dmarc@{$name}\""]], false));
}

/**
 * @return array<string, array{0: string, 1: string}>
 */
function healthNameservers(): array
{
    return ['ns1.northname.example' => ['192.0.34.125', '2620:0:2d0:125::1'], 'ns2.northname.example' => ['192.0.34.126', '2620:0:2d0:126::1']];
}

/**
 * @param  list<string>  $nameservers
 */
function nameserverAnswers(FakeDnsLookup $dns, string $address, string $name, string $serial, array $nameservers): void
{
    $dns->onServer($address, $name, 'SOA', FakeDnsLookup::answer($name, ['SOA' => ["ns1.northname.example. hostmaster.northname.example. {$serial} 10800 3600 604800 3600"]]));
    $dns->onServer($address, $name, 'NS', FakeDnsLookup::answer($name, ['NS' => $nameservers]));
}

function dsText(DsData $ds): string
{
    return "{$ds->keyTag} {$ds->algorithm} {$ds->digestType} ".strtoupper($ds->digest);
}

function healthOf(Domain $domain): HealthReport
{
    return app(DomainHealth::class)->check($domain->refresh());
}

it('finds nothing wrong with a healthy domain', function () {
    $report = healthOf($this->domain);

    expect($report->status())->toBe(HealthSeverity::Ok)
        ->and(array_map(fn (Finding $finding): string => $finding->code, $report->findings))
        ->toBe(['delegation.ok', 'nameservers.ok', 'dnssec.ok', 'web.ok', 'tls.ok', 'tls.ok', 'mail.ok', 'expiry.ok']);
});

it('finds what is wrong with each broken set-up', function (Closure $break, string $code, HealthSeverity $severity) {
    $break($this->dns, $this->tls, $this->domain);
    $report = healthOf($this->domain);
    $finding = $report->find($code);

    expect($finding)->not->toBeNull('Expected '.$code.' among '.implode(', ', array_map(fn (Finding $f): string => $f->code, $report->findings)))
        ->and($finding?->severity)->toBe($severity)
        ->and($report->status()->rank())->toBeGreaterThanOrEqual($severity->rank());

    // Every finding reads as words, not as its code.
    [$title] = HealthTexts::text($finding, $this->domain, true);
    expect($title)->not->toBe($code);
})->with([
    'not delegated' => [function (FakeDnsLookup $dns) {
        foreach (['a.gtld-servers.net', 'b.gtld-servers.net'] as $parent) {
            $dns->onServer($parent, 'oma-nimi.com', 'NS', new DnsAnswer(DnsAnswer::NXDOMAIN, true));
        }
    }, 'delegation.missing', HealthSeverity::Bad],
    'other nameservers than the registry lists' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls, Domain $domain) {
        $domain->nameservers()->where('hostname', 'ns2.northname.example')->update(['hostname' => 'ns2.old-dns.example']);
    }, 'delegation.mismatch', HealthSeverity::Warn],
    'a nameserver change on its way' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls, Domain $domain) {
        $domain->nameservers()->where('hostname', 'ns2.northname.example')->update(['hostname' => 'ns2.new-dns.example']);
        $domain->registryOperations()->create([
            'backend' => 'dynadot', 'type' => 'set_nameservers', 'status' => 'succeeded', 'request' => [], 'finished_at' => now()->subHour(),
        ]);
    }, 'delegation.changing', HealthSeverity::Info],
    'one nameserver' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls, Domain $domain) {
        foreach (['a.gtld-servers.net', 'b.gtld-servers.net'] as $parent) {
            $dns->onServer($parent, 'oma-nimi.com', 'NS', FakeDnsLookup::answer('oma-nimi.com', ['NS' => ['ns1.northname.example.']], false, 'authority'));
        }
        $domain->nameservers()->where('hostname', 'ns2.northname.example')->delete();
    }, 'delegation.single', HealthSeverity::Warn],
    'a nameserver without an address' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls, Domain $domain) {
        foreach (['a.gtld-servers.net', 'b.gtld-servers.net'] as $parent) {
            $dns->onServer($parent, 'oma-nimi.com', 'NS', FakeDnsLookup::answer('oma-nimi.com', ['NS' => ['ns1.northname.example.', 'ns2.northname.example.', 'ns3.nowhere.example.']], false, 'authority'));
        }
    }, 'nameservers.no_address', HealthSeverity::Bad],
    'a nameserver with a private address' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('ns2.northname.example', 'A', FakeDnsLookup::answer('ns2.northname.example', ['A' => ['10.77.0.1']], false));
    }, 'nameservers.private_address', HealthSeverity::Bad],
    'a nameserver that doesn’t answer' => [function (FakeDnsLookup $dns) {
        $dns->silence('192.0.34.126')->silence('2620:0:2d0:126::1');
    }, 'nameservers.unreachable', HealthSeverity::Bad],
    'a nameserver silent over IPv6 only' => [function (FakeDnsLookup $dns) {
        $dns->silence('2620:0:2d0:126::1');
    }, 'nameservers.unreachable', HealthSeverity::Warn],
    'a lame nameserver' => [function (FakeDnsLookup $dns) {
        $dns->onServer('192.0.34.126', 'oma-nimi.com', 'SOA', new DnsAnswer(DnsAnswer::REFUSED));
    }, 'nameservers.lame', HealthSeverity::Bad],
    'nameservers out of sync' => [function (FakeDnsLookup $dns) {
        nameserverAnswers($dns, '192.0.34.126', 'oma-nimi.com', '2026092700', ['ns1.northname.example.', 'ns2.northname.example.']);
    }, 'nameservers.out_of_sync', HealthSeverity::Warn],
    'a zone naming other nameservers' => [function (FakeDnsLookup $dns) {
        nameserverAnswers($dns, '192.0.34.125', 'oma-nimi.com', '2026092801', ['ns1.northname.example.', 'ns9.elsewhere.example.']);
    }, 'nameservers.zone_differs', HealthSeverity::Warn],
    'a DS record that matches no key' => [function (FakeDnsLookup $dns) {
        foreach (['a.gtld-servers.net', 'b.gtld-servers.net'] as $parent) {
            $dns->onServer($parent, 'oma-nimi.com', 'DS', FakeDnsLookup::answer('oma-nimi.com', ['DS' => ['12345 13 2 '.str_repeat('AB', 32)]]));
        }
    }, 'dnssec.ds_mismatch', HealthSeverity::Bad],
    'signatures that don’t validate' => [function (FakeDnsLookup $dns) {
        $dns->validates('oma-nimi.com', DnssecValidation::Bogus);
    }, 'dnssec.bogus', HealthSeverity::Bad],
    'no DNSSEC' => [function (FakeDnsLookup $dns) {
        foreach (['a.gtld-servers.net', 'b.gtld-servers.net'] as $parent) {
            $dns->onServer($parent, 'oma-nimi.com', 'DS', new DnsAnswer(DnsAnswer::NOERROR, true));
        }
        foreach (healthNameservers() as $addresses) {
            foreach ($addresses as $address) {
                $dns->onServer($address, 'oma-nimi.com', 'DNSKEY', new DnsAnswer(DnsAnswer::NOERROR, true));
            }
        }
    }, 'dnssec.off', HealthSeverity::Info],
    'signed, without a DS record yet' => [function (FakeDnsLookup $dns) {
        foreach (['a.gtld-servers.net', 'b.gtld-servers.net'] as $parent) {
            $dns->onServer($parent, 'oma-nimi.com', 'DS', new DnsAnswer(DnsAnswer::NOERROR, true));
        }
    }, 'dnssec.not_published', HealthSeverity::Info],
    'no website' => [function (FakeDnsLookup $dns) {
        foreach (['oma-nimi.com', 'www.oma-nimi.com'] as $host) {
            foreach (['A', 'AAAA'] as $type) {
                $dns->onResolver($host, $type, new DnsAnswer(DnsAnswer::NOERROR));
            }
        }
    }, 'web.none', HealthSeverity::Info],
    'no www' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('www.oma-nimi.com', 'A', new DnsAnswer(DnsAnswer::NXDOMAIN))->onResolver('www.oma-nimi.com', 'AAAA', new DnsAnswer(DnsAnswer::NXDOMAIN));
    }, 'web.www_missing', HealthSeverity::Warn],
    'nothing on the domain itself' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('oma-nimi.com', 'A', new DnsAnswer(DnsAnswer::NOERROR))->onResolver('oma-nimi.com', 'AAAA', new DnsAnswer(DnsAnswer::NOERROR));
    }, 'web.apex_missing', HealthSeverity::Warn],
    'an expired certificate' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls) {
        $tls->set('oma-nimi.com', new TlsResult(TlsState::Expired, CarbonImmutable::now()->subDays(3), ['oma-nimi.com']));
    }, 'tls.expired', HealthSeverity::Bad],
    'a certificate for another name' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls) {
        $tls->set('www.oma-nimi.com', new TlsResult(TlsState::NameMismatch, CarbonImmutable::now()->addDays(50), ['oma-nimi.com']));
    }, 'tls.name_mismatch', HealthSeverity::Bad],
    'a certificate nobody trusts' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls) {
        $tls->set('oma-nimi.com', new TlsResult(TlsState::Untrusted, CarbonImmutable::now()->addYear(), ['oma-nimi.com']));
    }, 'tls.untrusted', HealthSeverity::Bad],
    'no HTTPS' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls) {
        $tls->set('oma-nimi.com', new TlsResult(TlsState::None));
    }, 'tls.none', HealthSeverity::Warn],
    'a certificate about to expire' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls) {
        $tls->set('oma-nimi.com', new TlsResult(TlsState::Valid, CarbonImmutable::now()->addDays(5), ['oma-nimi.com']));
    }, 'tls.expiring', HealthSeverity::Warn],
    'no mail servers' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('oma-nimi.com', 'MX', new DnsAnswer(DnsAnswer::NOERROR));
    }, 'mail.none', HealthSeverity::Info],
    'no email, but without SPF' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('oma-nimi.com', 'MX', FakeDnsLookup::answer('oma-nimi.com', ['MX' => ['0 .']], false));
        $dns->onResolver('oma-nimi.com', 'TXT', new DnsAnswer(DnsAnswer::NOERROR));
    }, 'mail.no_email_incomplete', HealthSeverity::Info],
    'a mail server that doesn’t resolve' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('mail.oma-nimi.com', 'A', new DnsAnswer(DnsAnswer::NXDOMAIN));
    }, 'mail.mx_unresolvable', HealthSeverity::Bad],
    'no SPF' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('oma-nimi.com', 'TXT', FakeDnsLookup::answer('oma-nimi.com', ['TXT' => ['"google-site-verification=abc"']], false));
    }, 'mail.spf_missing', HealthSeverity::Warn],
    'two SPF records' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('oma-nimi.com', 'TXT', FakeDnsLookup::answer('oma-nimi.com', ['TXT' => ['"v=spf1 mx -all"', '"v=spf1 include:_spf.google.com ~all"']], false));
    }, 'mail.spf_multiple', HealthSeverity::Bad],
    'SPF that lets anyone send' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('oma-nimi.com', 'TXT', FakeDnsLookup::answer('oma-nimi.com', ['TXT' => ['"v=spf1 mx +all"']], false));
    }, 'mail.spf_allows_all', HealthSeverity::Bad],
    'SPF with a typo' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('oma-nimi.com', 'TXT', FakeDnsLookup::answer('oma-nimi.com', ['TXT' => ['"v=spf1 inclde:_spf.google.com -all"']], false));
    }, 'mail.spf_invalid', HealthSeverity::Warn],
    'SPF that includes a domain without one' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('_spf.example.net', 'TXT', new DnsAnswer(DnsAnswer::NXDOMAIN));
    }, 'mail.spf_include_missing', HealthSeverity::Bad],
    'SPF that needs too many lookups' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('_spf.example.net', 'TXT', FakeDnsLookup::answer('_spf.example.net', ['TXT' => ['"v=spf1 a mx ptr a:b.example.net a:c.example.net mx:d.example.net mx:e.example.net exists:f.example.net exists:g.example.net -all"']], false));
    }, 'mail.spf_lookups', HealthSeverity::Bad],
    'no DMARC' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('_dmarc.oma-nimi.com', 'TXT', new DnsAnswer(DnsAnswer::NXDOMAIN));
    }, 'mail.dmarc_missing', HealthSeverity::Warn],
    'DMARC without a policy' => [function (FakeDnsLookup $dns) {
        $dns->onResolver('_dmarc.oma-nimi.com', 'TXT', FakeDnsLookup::answer('_dmarc.oma-nimi.com', ['TXT' => ['"v=DMARC1; rua=mailto:dmarc@oma-nimi.com"']], false));
    }, 'mail.dmarc_invalid', HealthSeverity::Warn],
    'expiring within a month' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls, Domain $domain) {
        $domain->update(['expires_at' => now()->addDays(20)]);
    }, 'expiry.soon', HealthSeverity::Warn],
    'expiring within a week' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls, Domain $domain) {
        $domain->update(['expires_at' => now()->addDays(3)]);
    }, 'expiry.soon', HealthSeverity::Bad],
    'expired' => [function (FakeDnsLookup $dns, FakeTlsProbe $tls, Domain $domain) {
        $domain->update(['expires_at' => now()->subDays(2)]);
    }, 'expiry.expired', HealthSeverity::Bad],
]);

it('checks domains whose ending is a part of the zone above it, such as .co.at', function () {
    $this->domain->tld()->update(['name' => 'co.at']);
    $this->domain->update(['name' => 'oma-nimi.co.at']);
    $this->dns->onResolver('co.at', 'SOA', FakeDnsLookup::answer('at', ['SOA' => ['ns1.at.example. hostmaster.at.example. 1 2 3 4 5']], section: 'authority'));
    $this->dns->onResolver('at', 'NS', FakeDnsLookup::answer('at', ['NS' => ['ns1.at.example.']]));
    $this->dns->onServer('ns1.at.example', 'oma-nimi.co.at', 'NS', FakeDnsLookup::answer('oma-nimi.co.at', ['NS' => array_map(fn (string $host): string => $host.'.', DnsZones::nameservers())], false, 'authority'));

    $report = healthOf($this->domain->refresh());

    expect($report->has('check.unavailable'))->toBeFalse()
        ->and($report->has('delegation.ok'))->toBeTrue();
});

it('asks about endings that dig takes for words of its own, such as .in, .ch and .mx', function () {
    Process::fake(['*' => Process::result('; fully validated')]);
    $dig = new DigLookup;
    $dig->resolve('in', 'DS');
    $dig->ask('192.0.2.53', 'ch', 'NS');

    expect($dig->validation('mx', 'SOA'))->toBe(DnssecValidation::Secure);

    foreach ([['in', 'DS'], ['ch', 'NS'], ['mx', 'SOA']] as [$name, $type]) {
        Process::assertRan(fn (PendingProcess $process): bool => array_slice((array) $process->command, -4) === ['-q', $name, '-t', $type]);
    }
});

it('says nothing about what an SPF record includes while nobody answers for it', function () {
    $this->dns->onResolver('_spf.example.net', 'TXT', new DnsAnswer(DnsAnswer::SERVFAIL));

    expect(healthOf($this->domain)->has('mail.ok'))->toBeTrue();
});

it('never guesses the alarming answer when it can’t ask', function () {
    // Our own resolver is down: nothing about the domain can be told.
    $this->dns->onResolver('com', 'NS', DnsAnswer::timeout());
    $report = healthOf($this->domain);

    expect($report->status())->toBe(HealthSeverity::Unknown)
        ->and($report->has('check.unavailable'))->toBeTrue()
        ->and($report->has('delegation.missing'))->toBeFalse()
        ->and($report->has('expiry.ok'))->toBeTrue();

    // The registry's servers don't answer: the delegation is unknown, not missing.
    healthyDomain($this->dns);
    $this->dns->silence('a.gtld-servers.net')->silence('b.gtld-servers.net');
    $report = healthOf($this->domain);

    expect($report->has('delegation.unknown'))->toBeTrue()
        ->and($report->has('delegation.missing'))->toBeFalse()
        ->and($report->has('nameservers.unreachable'))->toBeFalse();
});

it('keeps the latest check, and checks on demand at most once in a while', function () {
    $check = app(HealthChecks::class)->run($this->domain);

    expect($check->status)->toBe(HealthSeverity::Ok)
        ->and($check->report()?->findings)->toHaveCount(8)
        ->and(DomainHealthCheck::query()->count())->toBe(1);

    // A customer asks: the job runs (the queue is synchronous in tests) and the result replaces the old one.
    $this->tls->set('oma-nimi.com', new TlsResult(TlsState::None));
    $this->travel(1)->minutes();

    Livewire::actingAs($this->user)->test(DomainHealthPanel::class, ['domain' => $this->domain])
        ->assertSee('Healthy')
        ->call('check')
        ->assertSet('problem', '')
        ->assertSee('Needs attention')
        ->assertSee('oma-nimi.com has no HTTPS')
        ->call('check')
        ->assertSee('The domain was checked a moment ago.');

    expect(DomainHealthCheck::query()->sole())
        ->status->toBe(HealthSeverity::Warn)
        ->requested_at->toBeNull();
});

it('shows the health on the domain page and in the domain list, to members only', function () {
    app(HealthChecks::class)->run($this->domain);

    $this->actingAs($this->user)->get(route('account.domains.show', $this->domain))
        ->assertOk()
        ->assertSee('Health')
        ->assertSee('Healthy')
        ->assertSee('DNSSEC is on and valid');

    $this->actingAs($this->user)->get(route('account.domains'))->assertSee('Healthy');

    [$stranger] = clientAreaDomain($this->registry, 'toinen.com');

    $this->actingAs($stranger)->get(route('account.domains.show', $this->domain))->assertNotFound();
    Livewire::actingAs($stranger)->test(DomainHealthPanel::class, ['domain' => $this->domain])->assertStatus(404);
});

it('links each problem to where it is fixed', function () {
    $this->dns->onResolver('oma-nimi.com', 'TXT', new DnsAnswer(DnsAnswer::NOERROR));
    $this->dns->onResolver('_dmarc.oma-nimi.com', 'TXT', new DnsAnswer(DnsAnswer::NXDOMAIN));
    $report = healthOf($this->domain);

    expect(HealthTexts::fix($report->find('mail.spf_missing'), $this->domain, true)[1])
        ->toBe(route('account.domains.dns.templates.show', [$this->domain, 'spf']))
        ->and(HealthTexts::fix($report->find('mail.dmarc_missing'), $this->domain, false)[1])
        ->toBe(route('account.domains.dns.templates.show', [$this->domain, 'dmarc']));
});

it('queues the nightly checks for active domains not checked lately, spread out', function () {
    Queue::fake();
    [, , $other] = clientAreaDomain($this->registry, 'toinen.com');
    [, , $gone] = clientAreaDomain($this->registry, 'poissa.com');
    $gone->update(['status' => DomainStatus::Expired]);
    DomainHealthCheck::create(['domain_id' => $other->id, 'status' => HealthSeverity::Ok, 'findings' => [], 'checked_at' => now()->subHours(2)]);

    $this->artisan('domains:check-health')->assertSuccessful();

    Queue::assertPushed(CheckDomainHealth::class, 1);
    Queue::assertPushed(CheckDomainHealth::class, fn (CheckDomainHealth $job): bool => $job->domainId === $this->domain->id);
});

it('checks one domain from the command line and prints what it found', function () {
    $this->dns->validates('oma-nimi.com', DnssecValidation::Bogus);

    $this->artisan('domains:check-health', ['domain' => 'oma-nimi.com'])
        ->expectsOutputToContain('dnssec.bogus')
        ->expectsOutputToContain('oma-nimi.com: bad')
        ->assertSuccessful();
});
