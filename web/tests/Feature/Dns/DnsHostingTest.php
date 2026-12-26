<?php

use App\Dns\DnsError;
use App\Enums\AccountRole;
use App\Enums\DelayedChangeStatus;
use App\Enums\DnsRecordType;
use App\Enums\DnsZoneStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\DelayedChange;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Registry\BackendManager;
use App\Registry\Data\Nameserver;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
});

it('sets up a zone with Northname’s nameservers and the no-email records, and changes nothing at the registry', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('DNS hosting')
        ->assertSee(route('account.domains.dns', $domain));

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertOk()
        ->assertSee('Set up the zone');

    $this->actingAs($user)->post(route('account.domains.dns.host', $domain))
        ->assertRedirect(route('account.domains.dns', $domain))
        ->assertSessionHas('status');

    $zone = DnsZone::query()->sole();

    expect($zone->name)->toBe('oma-nimi.com')
        ->and($zone->account_id)->toBe($domain->account_id)
        ->and($zone->isPublished())->toBeTrue()
        ->and($this->dns->lines('oma-nimi.com'))->toBe([
            '@ MX 3600 0 .',
            '@ NS 3600 ns1.northname.example.',
            '@ NS 3600 ns2.northname.example.',
            '@ TXT 3600 "v=spf1 -all"',
            '_dmarc TXT 3600 "v=DMARC1; p=reject;"',
        ])
        ->and(RegistryOperation::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'dns.zone_created')->where('user_id', $user->id)->exists())->toBeTrue();

    // Setting it up again just opens the same zone.
    $this->actingAs($user)->post(route('account.domains.dns.host', $domain))->assertSessionHasNoErrors();

    expect(DnsZone::query()->count())->toBe(1);
});

it('points a domain at Northname DNS through the registry, and through the change delay when the account has it', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $domain->nameservers()->create(['hostname' => 'ns1.other-dns.example', 'position' => 1]);
    $domain->nameservers()->create(['hostname' => 'ns2.other-dns.example', 'position' => 2]);

    $this->actingAs($user)->post(route('account.domains.dns.host', $domain));

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertSee('No: the registry lists other nameservers.')
        ->assertSee('Use Northname DNS');

    $this->actingAs($user)->post(route('account.domains.dns.delegate', $domain))
        ->assertRedirect(route('account.domains.dns', $domain))
        ->assertSessionHasNoErrors();

    $operation = clientAreaOperation(RegistryOperationType::SetNameservers);

    expect($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->getAttribute('request'))->toBe(['nameservers' => [
            ['hostname' => 'ns1.northname.example', 'addresses' => []],
            ['hostname' => 'ns2.northname.example', 'addresses' => []],
        ]])
        ->and($domain->nameservers()->pluck('hostname')->all())->toBe(['ns1.northname.example', 'ns2.northname.example'])
        ->and(AuditLog::query()->where('event', 'dns.delegation_requested')->exists())->toBeTrue();

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertSee('Yes: the registry lists our nameservers.')
        ->assertDontSee('>Use Northname DNS<', false);

    // With the change delay on, the owners have the last word.
    [$delayed, , $other] = clientAreaDomain($this->registry, 'viive.com', account: ['change_delay' => true]);
    $this->actingAs($delayed)->post(route('account.domains.dns.host', $other));
    $this->actingAs($delayed)->post(route('account.domains.dns.delegate', $other))->assertSessionHasNoErrors();

    expect(DelayedChange::query()->where('domain_id', $other->id)->sole()->status)->toBe(DelayedChangeStatus::Waiting)
        ->and(RegistryOperation::query()->where('domain_id', $other->id)->count())->toBe(0);
});

it('makes the zone of a domain that lands on Northname’s nameservers by itself', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    // Typed in on the domain page instead of using the DNS page.
    $this->actingAs($user)
        ->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.northname.example\nns2.northname.example"])
        ->assertSessionHasNoErrors();

    $zone = DnsZone::query()->sole();

    expect($zone->domain_id)->toBe($domain->id)
        ->and($this->dns->has('oma-nimi.com'))->toBeTrue()
        ->and(AuditLog::query()->where('event', 'dns.zone_created')->whereNull('user_id')->exists())->toBeTrue();

    // Other nameservers make no zone.
    [$other, , $elsewhere] = clientAreaDomain($this->registry, 'muualla.com');
    $this->actingAs($other)->put(route('account.domains.nameservers', $elsewhere), ['nameservers' => "ns1.example.net\nns2.example.net"]);

    expect(DnsZone::query()->count())->toBe(1);
});

it('won’t point a domain here while its old DNS host’s DS record is at the registry, or before the zone is published', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $domain->dsRecords()->create(['key_tag' => 2371, 'algorithm' => 13, 'digest_type' => 2, 'digest' => str_repeat('ab', 32)]);
    $this->actingAs($user)->post(route('account.domains.dns.host', $domain));

    $this->actingAs($user)->post(route('account.domains.dns.delegate', $domain))
        ->assertSessionHasErrorsIn('dnsDelegate', ['delegate']);

    expect(session('errors')->getBag('dnsDelegate')->first('delegate'))->toContain('still publishes a DS record');

    [$second, , $unpublished] = clientAreaDomain($this->registry, 'kesken.com');
    $this->dns->failNext('createZone', DnsError::retryable(DnsError::UNREACHABLE, 'PowerDNS did not answer.'));
    $this->actingAs($second)->post(route('account.domains.dns.host', $unpublished));

    $this->actingAs($second)->get(route('account.domains.dns', $unpublished))->assertSee('Publishing');
    $this->actingAs($second)->post(route('account.domains.dns.delegate', $unpublished))
        ->assertSessionHasErrorsIn('dnsDelegate', ['delegate']);

    expect(RegistryOperation::query()->where('type', RegistryOperationType::SetNameservers->value)->count())->toBe(0);
});

it('adds, changes and removes records, and the provider publishes each change', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);

    $this->actingAs($user)
        ->post(route('account.domains.dns.records.store', $domain), ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.10', 'ttl' => 300])
        ->assertRedirect(route('account.domains.dns', $domain))
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->post(route('account.domains.dns.records.store', $domain), ['name' => 'WWW.oma-nimi.com', 'type' => 'AAAA', 'value' => '2001:DB8:0:0::10', 'ttl' => 300]);

    $this->actingAs($user)
        ->post(route('account.domains.dns.records.store', $domain), ['name' => 'blogi', 'type' => 'CNAME', 'value' => 'blogs.example.net.', 'ttl' => 3600]);

    expect($this->dns->lines('oma-nimi.com'))->toContain('www A 300 192.0.2.10', 'www AAAA 300 2001:db8::10', 'blogi CNAME 3600 blogs.example.net.')
        ->and($zone->refresh()->isPublished())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'dns.record_added')->count())->toBe(3);

    $record = DnsRecord::query()->where('name', 'www')->where('type', 'A')->sole();

    $this->actingAs($user)->get(route('account.domains.dns.records.edit', [$domain, $record]))
        ->assertOk()
        ->assertSee('192.0.2.10');

    $this->actingAs($user)
        ->put(route('account.domains.dns.records.update', [$domain, $record]), ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.20', 'ttl' => 300])
        ->assertRedirect(route('account.domains.dns', $domain));

    $this->actingAs($user)->delete(route('account.domains.dns.records.destroy', [$domain, DnsRecord::query()->where('name', 'blogi')->sole()]));

    expect($this->dns->lines('oma-nimi.com'))->toContain('www A 300 192.0.2.20')
        ->not->toContain('www A 300 192.0.2.10')
        ->not->toContain('blogi CNAME 3600 blogs.example.net.')
        ->and(AuditLog::query()->where('event', 'dns.record_changed')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'dns.record_removed')->exists())->toBeTrue();

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertOk()
        ->assertSee('192.0.2.20')
        ->assertSee('2001:db8::10')
        ->assertSee('Published');
});

it('publishes text as DNS wants it: quotes taken off, long text split, escapes kept', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $key = 'v=DKIM1; k=rsa; p='.str_repeat('A', 300);

    $this->actingAs($user)->post(route('account.domains.dns.records.store', $domain), ['name' => 'mail._domainkey', 'type' => 'TXT', 'value' => '"'.$key.'"', 'ttl' => 3600]);
    $this->actingAs($user)->post(route('account.domains.dns.records.store', $domain), ['name' => 'sanoma', 'type' => 'TXT', 'value' => 'sanoi "hei" \\ ja lähti', 'ttl' => 3600]);

    $dkim = DnsRecord::query()->where('name', 'mail._domainkey')->sole();
    $saying = DnsRecord::query()->where('name', 'sanoma')->sole();

    expect($dkim->content)->toBe('"'.substr($key, 0, 255).'" "'.substr($key, 255).'"')
        ->and($saying->content)->toBe('"sanoi \\"hei\\" \\\\ ja l\\195\\164hti"');

    // The edit page gives the text back as it was typed.
    $this->actingAs($user)->get(route('account.domains.dns.records.edit', [$domain, $saying]))
        ->assertSee('sanoi &quot;hei&quot; \\ ja lähti', false);
});

it('explains a record mistake next to the form and publishes nothing', function (string $name, string $type, string $value, string $field, string $problem) {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $zone->records()->create(['name' => 'www', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.1']);
    $zone->records()->create(['name' => 'kauppa', 'type' => DnsRecordType::CNAME, 'ttl' => 3600, 'content' => 'shops.example.net.']);
    $zone->records()->create(['name' => 'ali', 'type' => DnsRecordType::NS, 'ttl' => 3600, 'content' => 'ns1.example.net.']);
    $before = $this->dns->lines('oma-nimi.com');
    $count = DnsRecord::query()->count();

    $this->actingAs($user)
        ->from(route('account.domains.dns', $domain))
        ->post(route('account.domains.dns.records.store', $domain), ['name' => $name, 'type' => $type, 'value' => $value, 'ttl' => 3600])
        ->assertRedirect(route('account.domains.dns', $domain))
        ->assertSessionHasErrorsIn('dnsRecord', [$field]);

    expect(session('errors')->getBag('dnsRecord')->first($field))->toContain($problem)
        ->and(DnsRecord::query()->count())->toBe($count)
        ->and($this->dns->lines('oma-nimi.com'))->toBe($before);
})->with([
    'not an IPv4 address' => ['www', 'A', '192.0.2.300', 'value', 'is not an IPv4 address'],
    'not an IPv6 address' => ['www', 'AAAA', '2001:db8::zz', 'value', 'is not an IPv6 address'],
    'a name DNS can’t hold' => ['väärä nimi', 'A', '192.0.2.1', 'name', 'can be used in DNS'],
    'another domain' => ['www.example.net.', 'A', '192.0.2.1', 'name', 'is not inside'],
    'CNAME at the domain itself' => ['@', 'CNAME', 'example.net', 'value', 'can’t have a CNAME record'],
    'CNAME beside other records' => ['www', 'CNAME', 'example.net', 'value', 'already has other records'],
    'a record beside a CNAME' => ['kauppa', 'TXT', 'hello', 'value', 'has a CNAME record'],
    'a host name cut short' => ['posti', 'CNAME', 'mail', 'value', 'in full'],
    'MX beside no email' => ['@', 'MX', '10 mail.example.net', 'value', 'receives no email'],
    'no email with a priority' => ['@', 'MX', '10 .', 'value', 'a zero, a space and a full stop'],
    'a second SPF record' => ['@', 'TXT', 'v=spf1 include:_spf.example.net -all', 'value', 'already has an SPF record'],
    'NS at the domain itself' => ['@', 'NS', 'ns1.example.net', 'value', 'nameservers are ours'],
    'a record where a name is delegated' => ['ali', 'A', '192.0.2.1', 'value', 'handed to other nameservers'],
    'SRV without service and protocol' => ['sip', 'SRV', '10 5 5060 sip.example.net', 'value', 'service and the protocol'],
    'SRV port too high' => ['_sip._tcp', 'SRV', '10 5 70000 sip.example.net', 'value', 'at most 65535'],
    'CAA with an unknown tag' => ['@', 'CAA', '0 issuer "letsencrypt.org"', 'value', 'issuewild'],
    'TLSA digest of the wrong length' => ['_443._tcp', 'TLSA', '3 1 1 abcdef', 'value', 'length'],
    'a line break' => ['www', 'TXT', "one\ntwo", 'value', 'line breaks'],
    'the same record twice' => ['www', 'A', '192.0.2.1', 'value', 'already in the zone'],
]);

it('gives records of one name and type one TTL, as DNS publishes them', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->post(route('account.domains.dns.records.store', $domain), ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => 3600]);
    $this->actingAs($user)->post(route('account.domains.dns.records.store', $domain), ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.2', 'ttl' => 300]);

    expect(DnsRecord::query()->where('name', 'www')->pluck('ttl')->unique()->values()->all())->toBe([300])
        ->and($this->dns->lines('oma-nimi.com'))->toContain('www A 300 192.0.2.1', 'www A 300 192.0.2.2');
});

it('lets only owners and technical members change DNS, and shows the zone to the rest of the account only', function () {
    [$billing, $account, $domain, $zone] = northnameDnsDomain($this->registry, role: AccountRole::Billing);
    $record = $zone->records()->firstOrFail();

    $this->actingAs($billing)->get(route('account.domains.dns', $domain))
        ->assertOk()
        ->assertSee('Only the account’s owners and technical members can do this.')
        ->assertDontSee('Add the record');

    $this->actingAs($billing)->post(route('account.domains.dns.records.store', $domain), ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => 3600])
        ->assertSessionHasErrorsIn('dnsRecord', ['value']);
    $this->actingAs($billing)->get(route('account.domains.dns.records.edit', [$domain, $record]))->assertForbidden();
    $this->actingAs($billing)->delete(route('account.domains.dns.records.destroy', [$domain, $record]))->assertSessionHasErrorsIn('dnsRecordDelete', ['record']);

    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $this->actingAs($technical)->post(route('account.domains.dns.records.store', $domain), ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => 3600])
        ->assertSessionHasNoErrors();

    // Nobody outside the account finds the zone, its records or the page; staff have no client area.
    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get(route('account.domains.dns', $domain))->assertNotFound();
    $this->actingAs($stranger)->delete(route('account.domains.dns.records.destroy', [$domain, $record]))->assertNotFound();
    $this->actingAs(User::factory()->staff()->create())->get(route('account.domains.dns', $domain))->assertForbidden();

    // A record of another zone is not found through this domain.
    [$owner, , $mine] = northnameDnsDomain($this->registry, 'toinen.com');
    $this->actingAs($owner)->get(route('account.domains.dns.records.edit', [$mine, $record]))->assertNotFound();

    expect(DnsRecord::query()->whereKey($record->id)->exists())->toBeTrue();
});

it('deletes a zone only once the domain has left it, and ns1 and ns2 drop it', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->delete(route('account.domains.dns.destroy', $domain))
        ->assertSessionHasErrorsIn('dnsZoneDelete', ['zone']);

    expect($this->dns->has('oma-nimi.com'))->toBeTrue();

    $this->actingAs($user)->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.example.net\nns2.example.net"])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)->delete(route('account.domains.dns.destroy', $domain))
        ->assertRedirect(route('account.domains.dns', $domain))
        ->assertSessionHasNoErrors();

    expect(DnsZone::query()->count())->toBe(0)
        ->and(DnsRecord::query()->count())->toBe(0)
        ->and($this->dns->has('oma-nimi.com'))->toBeFalse()
        ->and(AuditLog::query()->where('event', 'dns.zone_deleted')->exists())->toBeTrue();

    $this->actingAs($user)->get(route('account.domains.dns', $domain))->assertSee('Set up the zone');
});

it('leaves a zone the provider has for someone else alone, tells staff and keeps trying', function () {
    $staff = User::factory()->staff()->create();
    [$user, , $domain] = clientAreaDomain($this->registry);
    $this->dns->takenBy('oma-nimi.com', 'northname-staging');

    $this->actingAs($user)->post(route('account.domains.dns.host', $domain))->assertSessionHasNoErrors();

    $zone = DnsZone::query()->sole();

    expect($zone->isPublished())->toBeFalse()
        ->and($zone->getAttribute('publish_error'))->toContain('belongs to northname-staging')
        ->and(AuditLog::query()->where('event', 'dns.publish_failed')->exists())->toBeTrue();

    Notification::assertSentToTimes($staff, DatabaseNotification::class, 1);

    // The customer only sees that it is being published; the error is for staff.
    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertSee('Publishing')
        ->assertDontSee('northname-staging');

    // The sweep tries again and doesn't tell staff twice.
    $this->artisan('dns:publish')->assertSuccessful();

    Notification::assertSentToTimes($staff, DatabaseNotification::class, 1);

    expect($zone->refresh()->getAttribute('publish_failures'))->toBe(2);
});

it('never hosts Northname’s own zones', function () {
    config(['northname.dns.reserved_zones' => ['kaupan-oma.fi']]);
    [$user, , $domain] = clientAreaDomain($this->registry, 'kaupan-oma.fi');

    $this->actingAs($user)->post(route('account.domains.dns.host', $domain))
        ->assertSessionHasErrorsIn('dnsZone', ['zone']);

    expect(DnsZone::query()->count())->toBe(0)
        ->and($this->dns->callCount('createZone'))->toBe(0);
});

it('publishes zones that are behind when the sweep runs', function () {
    [, , , $zone] = northnameDnsDomain($this->registry);
    $zone->records()->create(['name' => 'www', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.99']);
    $zone->increment('version');

    expect($this->dns->lines('oma-nimi.com'))->not->toContain('www A 3600 192.0.2.99');

    $this->artisan('dns:publish')->assertSuccessful();

    expect($this->dns->lines('oma-nimi.com'))->toContain('www A 3600 192.0.2.99')
        ->and($zone->refresh()->isPublished())->toBeTrue();
});

it('shows the zone’s status on the domain page and hides the typed DS form for zones Northname DNS signs', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('uses Northname DNS.')
        ->assertSee('Northname DNS publishes the DS record by itself.')
        ->assertDontSee('Add DS record');

    $this->actingAs($user)
        ->post(route('account.domains.ds.store', $domain), ['key_tag' => '2371', 'algorithm' => '13', 'digest_type' => '2', 'digest' => str_repeat('ab12', 16)])
        ->assertSessionHasErrorsIn('ds', ['digest']);

    expect(RegistryOperation::query()->where('type', RegistryOperationType::AddDs->value)->count())->toBe(0);
});

it('never adds a zone for a domain the registry lists with a mix of our nameservers and others', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.northname.example\nns2.example.net"]);

    expect(clientAreaOperation(RegistryOperationType::SetNameservers)->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and(DnsZone::query()->count())->toBe(0);
});

it('marks the zone deleting while the provider is away, and finishes once it answers', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $this->registry->setNameservers('oma-nimi.com', [new Nameserver('ns1.example.net'), new Nameserver('ns2.example.net')]);
    $domain->nameservers()->delete();

    $this->dns->failNext('deleteZone', DnsError::retryable(DnsError::UNREACHABLE, 'PowerDNS did not answer.'));
    $this->actingAs($user)->delete(route('account.domains.dns.destroy', $domain))->assertSessionHasNoErrors();

    expect($zone->refresh()->status)->toBe(DnsZoneStatus::Deleting)
        ->and($this->dns->has('oma-nimi.com'))->toBeTrue();

    $this->actingAs($user)->get(route('account.domains.dns', $domain))->assertSee('Being deleted');

    $this->artisan('dns:publish')->assertSuccessful();

    expect(DnsZone::query()->count())->toBe(0)
        ->and($this->dns->has('oma-nimi.com'))->toBeFalse();
});
