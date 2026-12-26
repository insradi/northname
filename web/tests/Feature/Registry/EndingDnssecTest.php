<?php

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHosting;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\FakeDnsLookup;
use App\Models\AuditLog;
use App\Models\Tld;
use App\Registry\BackendManager;

/*
 * P70: Dynadot's price list doesn't say which endings support DNSSEC, so for a long time the catalogue said "no" for all of them.
 */

beforeEach(function () {
    $this->dns = new FakeDnsLookup;
    app()->instance(DnsLookup::class, $this->dns);
});

it('finds out from the DNS which endings support DNSSEC, and asks only about those nobody knows', function () {
    foreach (['net', 'to', 'co.uk', 'co.at', 'quiet', 'broken'] as $name) {
        Tld::factory()->create(['name' => $name, 'supports_dnssec' => null]);
    }

    // Set by somebody, and of another registry.
    Tld::factory()->create(['name' => 'org', 'supports_dnssec' => false]);
    Tld::factory()->ax()->create(['supports_dnssec' => null]);

    $signed = fn (string $name) => $this->dns->onResolver($name, 'DS', FakeDnsLookup::answer($name, ['DS' => ['4711 13 2 '.str_repeat('ab', 32)]]));
    array_map($signed, ['net', 'co.uk', 'at', 'org', 'ax']);
    $this->dns->onResolver('quiet', 'DS', DnsAnswer::timeout());
    $this->dns->onResolver('broken', 'DS', new DnsAnswer(DnsAnswer::SERVFAIL));
    // .co.uk is a zone of its own; the names in .co.at stand in the zone of .at.
    $this->dns->onResolver('co.uk', 'SOA', FakeDnsLookup::answer('co.uk', ['SOA' => ['ns1.example. hostmaster.example. 1 2 3 4 5']]));
    $this->dns->onResolver('co.at', 'SOA', FakeDnsLookup::answer('at', ['SOA' => ['ns1.example. hostmaster.example. 1 2 3 4 5']], section: 'authority'));

    $this->artisan('dynadot:learn-dnssec')->expectsOutput('DNSSEC: 3 more ending(s) support it, 1 don’t so far (to), 2 gave no answer.')->assertSuccessful();

    expect(Tld::query()->orderBy('name')->pluck('supports_dnssec', 'name')->all())
        ->toBe(['ax' => null, 'broken' => null, 'co.at' => true, 'co.uk' => true, 'net' => true, 'org' => false, 'quiet' => null, 'to' => null])
        // One entry for the lot.
        ->and(AuditLog::query()->where('event', 'catalogue.dnssec_learned')->sole()->context)->toMatchArray(['signed' => 3, 'endings' => 'co.at, co.uk, net']);

    // The next night the others are asked again, and .to has signed its zone.
    $signed('to');
    $this->dns->asked = [];
    $this->artisan('dynadot:learn-dnssec')->assertSuccessful();
    expect($this->dns->asked)->toBe(['broken DS', 'quiet DS', 'to DS'])
        ->and(Tld::query()->where('name', 'to')->sole()->supports_dnssec)->toBeTrue();
});

it('lets customers switch DNSSEC on once an ending is known to support it', function () {
    storefrontCatalogue();
    fakeDns();
    [$user, , $domain, $zone] = northnameDnsDomain(app(BackendManager::class)->fake());
    $domain->tld()->update(['supports_dnssec' => null]);

    expect(fn () => app(DnsHosting::class)->turnOnDnssec($zone->refresh(), $user))->toThrow(ClientAreaProblem::class);

    $this->dns->onResolver('com', 'DS', FakeDnsLookup::answer('com', ['DS' => ['19718 13 2 '.str_repeat('ab', 32)]]));
    $this->artisan('dynadot:learn-dnssec')->assertSuccessful();

    expect(fn () => app(DnsHosting::class)->turnOnDnssec($zone->refresh(), $user))->not->toThrow(ClientAreaProblem::class);
});
