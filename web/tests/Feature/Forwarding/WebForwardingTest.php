<?php

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHistory;
use App\Dns\Templates\TemplateApplier;
use App\Dns\Templates\TemplateLibrary;
use App\Dns\ZonePublisher;
use App\Enums\AccountRole;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Enums\DomainStatus;
use App\Enums\HealthSeverity;
use App\Forwarding\BoxRecords;
use App\Forwarding\ForwardTarget;
use App\Forwarding\LiveCheck;
use App\Forwarding\WebForwards;
use App\Forwarding\WebHosts;
use App\Health\Checks\WebCheck;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\FakeDnsLookup;
use App\Health\HealthContext;
use App\Health\Tls\FakeTlsProbe;
use App\Livewire\ClientArea\WebStatusPanel;
use App\Models\AuditLog;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\ServiceBoxStatus;
use App\Models\User;
use App\Models\WebForward;
use App\Notifications\MessageToOwner;
use App\Privacy\DataExport;
use App\Registry\BackendManager;
use App\ServiceBox\BoxConfiguration;
use App\Support\Localization\Locales;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;

/*
 * Web forwarding and parked pages (P61): what customers set up, the records and the box configuration that come of it,
 * and the live check. The box's own side (service-box/agent.php) is tested in ServiceBoxTest.
 */

const BOX = ['203.0.113.50', '2001:db8::50'];

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
    boxAt(BOX);
});

/** @param list<string> $addresses */
function boxAt(array $addresses): void
{
    config()->set('northname.service_box.in_use', $addresses !== []);
    config()->set('northname.service_box.addresses', $addresses);
    config()->set('northname.service_box.published', $addresses);
}

/** @return array<string, string> */
function boxGets(): array
{
    return app(BoxConfiguration::class)->bundle()['files'];
}

/** @param array<string, mixed> $form */
function forwardForm(array $form = []): array
{
    return ['name' => '', 'www' => '1', 'target' => 'https://www.example.org', 'permanent' => '1', 'keep_path' => '1', ...$form];
}

it('sends a domain and www to another address: records, box and history, and undoing brings the website back', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $zone->records()->create(['name' => '@', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.10']);
    $zone->records()->create(['name' => 'www', 'type' => DnsRecordType::CNAME, 'ttl' => 3600, 'content' => 'oma-nimi.com.']);
    $zone->records()->create(['name' => 'www2', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.11']);

    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm(['target' => 'Example.ORG/kauppa']))
        ->assertRedirect(route('account.domains.web', $domain))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Visitors of oma-nimi.com, www.oma-nimi.com are sent to https://example.org/kauppa. That works within a few minutes, and this page tries it out.');

    expect(WebForward::query()->orderBy('host')->pluck('target', 'host')->all())->toBe(['oma-nimi.com' => 'https://example.org/kauppa', 'www.oma-nimi.com' => 'https://example.org/kauppa'])
        ->and($this->dns->lines('oma-nimi.com'))->toContain('@ A 300 203.0.113.50', '@ AAAA 300 2001:db8::50', 'www A 300 203.0.113.50', 'www AAAA 300 2001:db8::50', 'www2 A 3600 192.0.2.11', '@ MX 3600 0 .')
        ->not->toContain('@ A 3600 192.0.2.10')
        ->not->toContain('www CNAME 3600 oma-nimi.com.')
        ->and(boxGets()['nginx/kinds.map'])->toContain("oma-nimi.com \"f301\";\n", "www.oma-nimi.com \"f301\";\n")
        ->and(boxGets()['nginx/targets.map'])->toBe("oma-nimi.com \"https://example.org/kauppa\$nn_path\";\nwww.oma-nimi.com \"https://example.org/kauppa\$nn_path\";\n")
        ->and(app(BoxConfiguration::class)->bundle()['certificates'])->toContain('oma-nimi.com', 'www.oma-nimi.com')
        ->and(AuditLog::query()->where('event', 'web.forwarding_set')->where('user_id', $user->id)->exists())->toBeTrue();

    $this->actingAs($user)->get(route('account.domains.dns', $domain))->assertOk()->assertSee('Web forwarding')->assertSee('203.0.113.50');
    $this->actingAs($user)->get(route('account.domains.dns.history', $domain))->assertSee('Visitors of oma-nimi.com, www.oma-nimi.com are sent to https://example.org/kauppa');
    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertSee('→ https://example.org/kauppa');

    $change = DnsZoneChange::query()->where('kind', DnsChangeKind::ForwardingOn->value)->sole();
    $this->actingAs($user)->post(route('account.domains.dns.history.undo', [$domain, $change]))->assertSessionHasNoErrors();

    expect(WebForward::query()->count())->toBe(0)
        ->and($this->dns->lines('oma-nimi.com'))->toContain('@ A 3600 192.0.2.10', 'www CNAME 3600 oma-nimi.com.')
        ->not->toContain('@ A 300 203.0.113.50')
        ->and(boxGets()['nginx/kinds.map'])->not->toContain('oma-nimi.com');
});

it('changes where a name leads, and stops forwarding it', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm(['name' => 'Kauppa', 'permanent' => '0', 'keep_path' => '0', 'target' => 'https://a.example/x?y=1#z']));
    $forward = WebForward::query()->sole();

    expect($forward->host)->toBe('kauppa.oma-nimi.com')
        ->and(boxGets()['nginx/kinds.map'])->toContain('kauppa.oma-nimi.com "f302";')
        ->and(boxGets()['nginx/targets.map'])->toBe("kauppa.oma-nimi.com \"https://a.example/x?y=1#z\";\n");

    $this->actingAs($user)->get(route('account.domains.web', [$domain, 'name' => 'kauppa']))
        ->assertOk()
        ->assertSee('Change where kauppa.oma-nimi.com leads')
        ->assertSee('value="https://a.example/x?y=1#z"', false);

    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm(['name' => 'kauppa', 'target' => 'https://b.example/']));

    expect(WebForward::query()->sole()->id)->toBe($forward->id)
        ->and(boxGets()['nginx/targets.map'])->toBe("kauppa.oma-nimi.com \"https://b.example\$request_uri\";\n");

    // Another domain's forward isn't found through this one.
    [$other, , $elsewhere] = northnameDnsDomain($this->registry, 'toinen.com');
    $this->actingAs($other)->delete(route('account.domains.web.forwards.destroy', [$elsewhere, $forward]))->assertNotFound();

    $this->actingAs($user)->delete(route('account.domains.web.forwards.destroy', [$domain, $forward]))
        ->assertRedirect(route('account.domains.web', $domain))
        ->assertSessionHas('status', 'Web forwarding of kauppa.oma-nimi.com is switched off.');

    expect(WebForward::query()->count())->toBe(0)
        ->and($this->dns->lines('oma-nimi.com'))->not->toContain('kauppa A 300 203.0.113.50')
        ->and(DnsZoneChange::query()->where('kind', DnsChangeKind::ForwardingOff->value)->exists())->toBeTrue();
});

it('undoes any change to where visitors go exactly, and an undo too', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $zone->records()->create(['name' => 'shop', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.10']);
    $forwards = app(WebForwards::class);
    $latest = fn (): DnsZoneChange => DnsZoneChange::query()->latest('id')->firstOrFail();
    $undo = fn (DnsZoneChange $change) => app(DnsHistory::class)->undo($change, $user);
    $leads = fn (): array => [WebForward::query()->pluck('target', 'name')->all(), $zone->records()->where('name', 'shop')->pluck('content')->all()];

    $forwards->set($domain, $user, 'shop', 'https://a.example', true, true);
    expect($leads())->toBe([['shop' => 'https://a.example'], []]);

    $undo($latest());
    expect($leads())->toBe([[], ['192.0.2.10']]);

    // Undoing the undo: forwarded again, and the record gone again.
    $undo($latest());
    expect($leads())->toBe([['shop' => 'https://a.example'], []])
        ->and($this->dns->lines('oma-nimi.com'))->toContain('shop A 300 203.0.113.50');

    // Sent somewhere else, and back to where it was, the kind included.
    $forwards->set($domain, $user, 'shop', 'https://b.example', false, false);
    $this->actingAs($user)->get(route('account.domains.dns.history', $domain))->assertSee('shop → https://a.example')->assertSee('shop → https://b.example');
    $undo($latest());
    expect(WebForward::query()->sole())->target->toBe('https://a.example')->permanent->toBeTrue()->keep_path->toBeTrue();

    // Saving it as it is changes nothing.
    $changes = DnsZoneChange::query()->count();
    $forwards->set($domain, $user, 'shop', 'https://a.example', true, true);
    expect(DnsZoneChange::query()->count())->toBe($changes);

    // Switched off, and on again from the page.
    $forwards->remove(WebForward::query()->sole(), $user);
    $off = $latest();
    $this->actingAs($user)->get(route('account.domains.dns.history', $domain))->assertSee(route('account.domains.dns.history.undo', [$domain, $off]));
    $this->actingAs($user)->post(route('account.domains.dns.history.undo', [$domain, $off]))->assertSessionHasNoErrors();
    expect($leads())->toBe([['shop' => 'https://a.example'], []]);

    // Never over what has taken its place since.
    $forwards->remove(WebForward::query()->sole(), $user);
    $off = $latest();
    $zone->records()->create(['name' => 'shop', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.11']);
    expect(fn () => $undo($off))->toThrow(ClientAreaProblem::class, 'shop.oma-nimi.com has A, AAAA or CNAME records now.')
        ->and($leads())->toBe([[], ['192.0.2.11']]);

    $forwards->set($domain, $user, 'shop', 'https://c.example', true, true);
    expect(fn () => $undo($off))->toThrow(ClientAreaProblem::class, 'The visitors of shop.oma-nimi.com are sent to another address.')
        ->and($leads())->toBe([['shop' => 'https://c.example'], []]);

    // Nor without a service box to do it.
    $forwards->remove(WebForward::query()->sole(), $user);
    boxAt([]);
    expect(fn () => $undo($latest()))->toThrow(ClientAreaProblem::class, 'isn’t available right now');
});

it('reads an address the way people write it', function (string $typed, string $target) {
    expect(ForwardTarget::parse($typed))->toBe($target)
        ->and(BoxConfiguration::webAddress($target, false))->toBe($target);
})->with([
    'without https' => ['www.example.org', 'https://www.example.org'],
    'with spaces around it' => ['  https://example.org/ ', 'https://example.org/'],
    'capitals' => ['HTTP://Example.ORG/Polku', 'http://example.org/Polku'],
    'its own port' => ['https://example.org:8443/a', 'https://example.org:8443/a'],
    'the usual port' => ['https://example.org:443/a', 'https://example.org/a'],
    'letters of another alphabet' => ['pääkaupunki.fi/hyvää', 'https://xn--pkaupunki-v2aa.fi/hyv%C3%A4%C3%A4'],
    'what nginx would read as something else' => ['https://example.org/$host"\'\\{};a?b=$c', 'https://example.org/%24host%22%27%5C%7B%7D;a?b=%24c'],
    'escaped already, and half escaped' => ['https://example.org/a%20b%zz', 'https://example.org/a%20b%25zz'],
    'a question and a place on the page' => ['example.org/?utm=a&b=1#osa-2', 'https://example.org/?utm=a&b=1#osa-2'],
]);

it('refuses an address visitors can’t be sent to', function (string $typed, string $problem) {
    expect(fn () => ForwardTarget::parse($typed))->toThrow(ClientAreaProblem::class, $problem);
})->with([
    'nothing' => ['  ', 'Write the address'],
    'a script' => ['javascript:alert(1)', 'Write a web address'],
    'another kind of address' => ['ftp://example.org/', 'Write a web address'],
    'an email address' => ['mailto:a@example.org', 'user name or password'],
    'a password' => ['https://user:secret@example.org/', 'user name or password'],
    'an IP address' => ['http://192.0.2.1/', 'Write a web address'],
    'an IPv6 address' => ['http://[2001:db8::1]/', 'Write a web address'],
    'one word' => ['localhost', 'Write a web address'],
    'an impossible port' => ['example.org:70000', 'Write a web address'],
    'a line break' => ["https://example.org/\nreturn 200", 'can’t contain spaces'],
    'far too long' => ['https://example.org/'.str_repeat('a', 1000), 'at most 1000 characters'],
]);

it('lets nothing but an address into the box’s files, whatever is in the database', function () {
    foreach (['https://example.org/$x', 'https://example.org/"; return 200 "', "https://example.org/\n", 'javascript:alert(1)', 'https://example.org/a b', '', 'https:///x'] as $target) {
        expect(BoxConfiguration::webAddress($target, false))->toBeNull();
    }

    expect(BoxConfiguration::label('pääkaupunki.fi'))->toBe('pääkaupunki.fi')
        ->and(BoxConfiguration::label('a"; b'))->toBeNull()
        ->and(BoxConfiguration::label("a.fi\n"))->toBeNull()
        ->and(BoxConfiguration::label('<b>a</b>.fi'))->toBeNull();

    $domain = Domain::factory()->create(['name' => 'paha.fi', 'unicode_name' => 'paha.fi']);
    $domain->webForwards()->create(['name' => '@', 'host' => 'paha.fi', 'target' => 'https://example.org/"; return 200 "', 'permanent' => true, 'keep_path' => false]);
    $domain->webForwards()->create(['name' => 'x', 'host' => 'x.paha.fi"; include /etc/passwd; "', 'target' => 'https://example.org', 'permanent' => true, 'keep_path' => false]);

    // Nobody forwards the box's own names either.
    $domain->webForwards()->create(['name' => 'y', 'host' => 'mx1.northname.example', 'target' => 'https://example.org', 'permanent' => true, 'keep_path' => false]);

    expect(boxGets()['nginx/kinds.map'])->toBe("fwd.northname.example \"own\";\nmx1.northname.example \"own\";\npark.northname.example \"own\";\n")
        ->and(boxGets()['nginx/targets.map'])->toBe('');
});

it('refuses what can’t work, next to the field it is about', function (array $form, string $field, string $problem) {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $zone->records()->create(['name' => 'ali', 'type' => DnsRecordType::NS, 'ttl' => 3600, 'content' => 'ns1.example.net.']);
    app(WebForwards::class)->set($domain, $user, 'blogi', 'https://kiertaa.oma-nimi.com', true, true);

    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm($form))
        ->assertSessionHasErrorsIn('webForward', [$field]);

    expect(session('errors')->getBag('webForward')->first($field))->toContain($problem)
        ->and(WebForward::query()->count())->toBe(1);
})->with([
    'an address that isn’t one' => [['target' => 'not an address'], 'target', 'can’t contain spaces'],
    'every name at once' => [['name' => '*'], 'name', 'can’t be forwarded'],
    'a name for machines' => [['name' => '_dmarc'], 'name', 'can’t be forwarded'],
    'another domain' => [['name' => 'www.example.net.'], 'name', 'is not inside'],
    'to itself' => [['name' => 'shop', 'target' => 'https://shop.oma-nimi.com/x'], 'target', 'can’t be forwarded to itself'],
    'in a circle' => [['name' => 'kiertaa', 'target' => 'https://blogi.oma-nimi.com'], 'target', 'round in a circle'],
    'a path behind a question' => [['target' => 'https://example.org/?a=1'], 'target', 'can’t take the rest'],
    'a name handed to other nameservers' => [['name' => 'ali'], 'target', 'handed to other nameservers'],
]);

it('forwards the domain only, when www is where its visitors are going', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $zone->records()->create(['name' => 'www', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.10']);

    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm(['target' => 'https://www.oma-nimi.com']))->assertSessionHasNoErrors();

    expect(WebForward::query()->pluck('name')->all())->toBe(['@'])
        ->and($this->dns->lines('oma-nimi.com'))->toContain('www A 3600 192.0.2.10', '@ A 300 203.0.113.50')
        ->not->toContain('www A 300 203.0.113.50');
});

it('keeps a forwarded name free of records that lead elsewhere, and takes the others', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    app(WebForwards::class)->set($domain, $user, 'a.kauppa', 'https://example.org', true, true);
    app(WebForwards::class)->set($domain, $user, '', 'https://example.org', true, true);
    $add = fn (string $name, string $type, string $value) => $this->actingAs($user)->post(route('account.domains.dns.records.store', $domain), ['name' => $name, 'type' => $type, 'value' => $value, 'ttl' => 3600]);

    foreach ([['@', 'A', '192.0.2.1'], ['a.kauppa', 'CNAME', 'example.net'], ['kauppa', 'NS', 'ns1.example.net']] as $record) {
        $add(...$record)->assertSessionHasErrorsIn('dnsRecord', ['value']);
        expect(session('errors')->getBag('dnsRecord')->first('value'))->toContain('Switch web forwarding off');
    }

    // Email, and what proves who the domain belongs to, live beside it.
    $add('@', 'TXT', 'google-site-verification=abc')->assertSessionHasNoErrors();
    $add('kauppa', 'A', '192.0.2.1')->assertSessionHasNoErrors();

    // A template that brings a website is stopped the same way.
    expect(fn () => app(TemplateApplier::class)->plan($zone->refresh(), app(TemplateLibrary::class)->find('github-pages'), '', ['user' => 'someone', 'site' => 'someone']))
        ->toThrow(ClientAreaProblem::class, 'Switch web forwarding off');
});

it('shows a page of ours for a domain without a website, until it has one', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);

    expect($this->dns->lines('oma-nimi.com'))->toContain('@ A 300 203.0.113.50', 'www A 300 203.0.113.50')
        ->and(boxGets()['nginx/kinds.map'])->toContain("oma-nimi.com \"parked\";\n", "www.oma-nimi.com \"parked\";\n")
        ->and(boxGets()['nginx/names.map'])->toBe("oma-nimi.com \"oma-nimi.com\";\nwww.oma-nimi.com \"oma-nimi.com\";\n");

    $this->actingAs($user)->get(route('account.domains.web', $domain))->assertOk()->assertSee('While there is no website')->assertSee('saying the domain is registered here');
    $this->actingAs($user)->get(route('account.domains.dns', $domain))->assertSee('its visitors see a page of ours');

    // For sale.
    $this->actingAs($user)->put(route('account.domains.web.page', $domain), ['page' => 'sale'])->assertSessionHasNoErrors();
    expect(boxGets()['nginx/kinds.map'])->toContain('oma-nimi.com "sale";')
        ->and(AuditLog::query()->where('event', 'web.parked_page_changed')->exists())->toBeTrue();

    // Nothing.
    $this->actingAs($user)->put(route('account.domains.web.page', $domain), ['page' => 'none'])->assertSessionHasNoErrors();
    expect(boxGets()['nginx/kinds.map'])->not->toContain('oma-nimi.com')
        ->and($this->dns->lines('oma-nimi.com'))->not->toContain('@ A 300 203.0.113.50')
        ->and($domain->refresh()->for_sale)->toBeFalse();

    // Back, and gone again with the first record that leads somewhere, also one for every name.
    $this->actingAs($user)->put(route('account.domains.web.page', $domain), ['page' => 'parked']);
    expect($this->dns->lines('oma-nimi.com'))->toContain('@ A 300 203.0.113.50');

    $this->actingAs($user)->post(route('account.domains.dns.records.store', $domain), ['name' => '*', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => 3600])->assertSessionHasNoErrors();
    expect($this->dns->lines('oma-nimi.com'))->not->toContain('@ A 300 203.0.113.50')
        ->not->toContain('www A 300 203.0.113.50')
        ->and(boxGets()['nginx/kinds.map'])->not->toContain('oma-nimi.com');
});

it('leaves www alone where other nameservers look after it', function () {
    [, , , $zone] = northnameDnsDomain($this->registry);
    $zone->records()->create(['name' => 'shop', 'type' => DnsRecordType::NS, 'ttl' => 3600, 'content' => 'ns1.example.net.']);
    expect(boxGets()['nginx/kinds.map'])->toContain('oma-nimi.com "parked";');

    $zone->records()->create(['name' => 'www', 'type' => DnsRecordType::NS, 'ttl' => 3600, 'content' => 'ns1.example.net.']);
    expect(boxGets()['nginx/kinds.map'])->not->toContain('oma-nimi.com')
        ->and(BoxRecords::names($zone))->toBe([]);
});

it('names a domain on its page in its own letters', function () {
    northnameDnsDomain($this->registry, 'xn--pkaupunki-v2aa.com');

    expect(boxGets()['nginx/names.map'])->toBe("www.xn--pkaupunki-v2aa.com \"pääkaupunki.com\";\nxn--pkaupunki-v2aa.com \"pääkaupunki.com\";\n");
});

it('parks only domains on our own nameservers', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $domain->nameservers()->create(['hostname' => 'ns1.northname.example', 'position' => 1]);
    $domain->nameservers()->create(['hostname' => 'ns1.other-dns.example', 'position' => 2]);

    $this->actingAs($user)->post(route('account.domains.dns.host', $domain));
    expect(boxGets()['nginx/kinds.map'])->not->toContain('oma-nimi.com');

    // Forwarding works from anywhere: the page says which records to add.
    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm(['name' => 'shop']))->assertSessionHasNoErrors();
    $this->actingAs($user)->get(route('account.domains.web', $domain))
        ->assertSee('Records to add')
        ->assertSee('203.0.113.50')
        ->assertSee('2001:db8::50')
        ->assertSee('fwd.northname.example')
        ->assertSee('once it uses Northname DNS');

    expect(boxGets()['nginx/kinds.map'])->toContain('shop.oma-nimi.com "f301";');
});

it('says a suspended domain is suspended, and forgets one that has left', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    app(WebForwards::class)->set($domain, $user, 'shop', 'https://example.org', true, true);
    $domain->update(['suspended_at' => now()]);

    expect(boxGets()['nginx/kinds.map'])->toContain('oma-nimi.com "suspended";', 'shop.oma-nimi.com "suspended";')
        ->and(boxGets()['nginx/targets.map'])->toBe('');

    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm())->assertSessionHasErrorsIn('webForward', ['target']);
    $this->actingAs($user)->get(route('account.domains.web', $domain))->assertOk()->assertDontSee('Send visitors there');

    // In its grace period the registry still leads people to it; after that it doesn't.
    $domain->update(['suspended_at' => null, 'status' => DomainStatus::Expired]);
    expect(boxGets()['nginx/kinds.map'])->toContain('shop.oma-nimi.com "f301";', "\nwww.oma-nimi.com \"parked\";");

    foreach ([DomainStatus::Redemption, DomainStatus::TransferredOut, DomainStatus::Deleted] as $status) {
        $domain->update(['status' => $status]);
        expect(boxGets()['nginx/kinds.map'])->not->toContain('oma-nimi.com')
            ->and(app(WebHosts::class)->of($domain->refresh()))->toBe([]);
    }
});

it('leads every forwarded and parked name to the new box when the box moves', function () {
    [, , , $zone] = northnameDnsDomain($this->registry);
    expect($zone->getAttribute('box_addresses'))->toBe('203.0.113.50 2001:db8::50')
        ->and(app(ZonePublisher::class)->behind())->toBe([]);

    boxAt(['198.51.100.7']);
    expect(app(ZonePublisher::class)->behind())->toBe([$zone->id]);
    $this->artisan('dns:publish')->assertSuccessful();

    expect($this->dns->lines('oma-nimi.com'))->toContain('@ A 300 198.51.100.7')
        ->not->toContain('@ A 300 203.0.113.50')
        ->not->toContain('@ AAAA 300 2001:db8::50')
        ->and(app(ZonePublisher::class)->behind())->toBe([]);

    // And nowhere once there is none.
    boxAt([]);
    $this->artisan('dns:publish');
    expect($this->dns->lines('oma-nimi.com'))->not->toContain('@ A 300 198.51.100.7');
});

it('offers nothing of it without a service box', function () {
    boxAt([]);
    [$user, , $domain] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertOk()->assertDontSee('Web forwarding');
    $this->actingAs($user)->get(route('account.domains.dns.templates', $domain))->assertOk()->assertDontSee('Web forwarding');
    $this->actingAs($user)->get(route('account.domains.web', $domain))->assertNotFound();
    $this->actingAs($user)->post(route('account.domains.web.forwards.store', $domain), forwardForm())->assertNotFound();
    $this->actingAs($user)->put(route('account.domains.web.page', $domain), ['page' => 'sale'])->assertNotFound();
    $this->get(route('for-sale', ['locale' => 'en', 'domain' => 'oma-nimi.com']))->assertNotFound();

    expect($this->dns->lines('oma-nimi.com'))->toHaveCount(5)
        ->and(fn () => app(WebForwards::class)->set($domain, $user, '', 'https://example.org', true, true))->toThrow(ClientAreaProblem::class);
});

it('lets owners and technical members change it, and everyone in the account see it', function () {
    [$billing, $account, $domain] = northnameDnsDomain($this->registry, role: AccountRole::Billing);

    $this->actingAs($billing)->get(route('account.domains.web', $domain))->assertOk()->assertSee('Only the account’s owners and technical members can do this.')->assertDontSee('Send visitors there');
    $this->actingAs($billing)->post(route('account.domains.web.forwards.store', $domain), forwardForm())->assertSessionHasErrorsIn('webForward', ['target']);
    $this->actingAs($billing)->put(route('account.domains.web.page', $domain), ['page' => 'none'])->assertSessionHasErrorsIn('webPage', ['page']);

    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $this->actingAs($technical)->post(route('account.domains.web.forwards.store', $domain), forwardForm())->assertSessionHasNoErrors();

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get(route('account.domains.web', $domain))->assertNotFound();
    $this->actingAs($stranger)->delete(route('account.domains.web.forwards.destroy', [$domain, WebForward::query()->firstOrFail()]))->assertNotFound();

    expect(WebForward::query()->count())->toBe(2);
});

it('has a limit to the names of one domain', function () {
    config()->set('northname.forwarding.max_per_domain', 2);
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $forwards = app(WebForwards::class);
    $forwards->set($domain, $user, '', 'https://example.org', true, true, true);

    expect(fn () => $forwards->set($domain, $user, 'kolmas', 'https://example.org', true, true))->toThrow(ClientAreaProblem::class, 'at most 2 forwarded names')
        ->and(WebForward::query()->count())->toBe(2);

    // Changing one of them is no new name.
    $forwards->set($domain, $user, 'www', 'https://example.net', true, true);
    expect(WebForward::query()->count())->toBe(2);
});

it('tries out what visitors get, the way they do', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    app(WebForwards::class)->set($domain, $user, '', 'https://example.org/kauppa', true, true, true);
    app(WebForwards::class)->set($domain, $user, 'uusi', 'https://example.org', false, false);
    app(WebForwards::class)->set($domain, $user, 'vanha', 'https://example.org', true, true);
    $lookup = new FakeDnsLookup;
    app()->instance(DnsLookup::class, $lookup);
    $server = config('northname.dns.nameserver_addresses')[0];

    foreach (['oma-nimi.com', 'www.oma-nimi.com', 'vanha.oma-nimi.com'] as $host) {
        $lookup->onServer($server, $host, 'A', FakeDnsLookup::answer($host, ['A' => [BOX[0]]]));
        $lookup->onServer($server, $host, 'AAAA', FakeDnsLookup::answer($host, ['AAAA' => ['2001:db8:0::50']]));
    }

    $lookup->onServer($server, 'uusi.oma-nimi.com', 'A', new DnsAnswer(DnsAnswer::NXDOMAIN));
    $lookup->onServer($server, 'uusi.oma-nimi.com', 'AAAA', new DnsAnswer(DnsAnswer::NXDOMAIN));

    Http::fake([
        'https://oma-nimi.com/' => Http::response('', 301, ['Location' => 'https://example.org/kauppa']),
        // No certificate yet: the browser gets no further than the greeting.
        'https://www.oma-nimi.com/' => Http::failedConnection('tlsv1 unrecognized name'),
        'http://www.oma-nimi.com/' => Http::response('', 301, ['Location' => 'https://example.org/kauppa']),
        // The box hasn't heard of the change.
        'https://vanha.oma-nimi.com/' => Http::response('', 301, ['Location' => 'https://before.example/']),
    ]);

    $results = app(LiveCheck::class)->run($domain);

    expect(array_map(fn (array $result): string => $result['status'][0], $results))->toBe([
        'oma-nimi.com' => 'Works',
        'uusi.oma-nimi.com' => 'On its way',
        'vanha.oma-nimi.com' => 'On its way',
        'www.oma-nimi.com' => 'Works, not over HTTPS yet',
    ])
        ->and($results['oma-nimi.com'])->toMatchArray(['text' => 'Visitors arrive at https://example.org/kauppa.', 'settled' => true])
        ->and($results['www.oma-nimi.com'])->toMatchArray(['text' => 'The certificate is on its way, usually within a few minutes.', 'settled' => false]);

    // Refused by the certificate authority: said in words, and no more waiting for it on the page.
    ServiceBoxStatus::query()->create(['certificates' => [['host' => 'www.oma-nimi.com', 'state' => 'failed', 'expires_at' => null, 'error' => 'CAA record for oma-nimi.com prevents issuance']]]);
    expect(app(LiveCheck::class)->run($domain)['www.oma-nimi.com'])->toMatchArray(['settled' => true])
        ->and(app(LiveCheck::class)->run($domain)['www.oma-nimi.com']['text'])->toContain('CAA records');

    Livewire::actingAs($user)->test(WebStatusPanel::class, ['domain' => $domain])
        ->assertSee('Trying it out…')
        ->call('check')
        ->assertSee('Works')
        ->assertSee('Something is still on its way')
        ->assertSeeHtml('wire:poll.8s="check"');

    // A page left open doesn't ask for ever.
    Livewire::actingAs($user)->test(WebStatusPanel::class, ['domain' => $domain, 'tries' => 74])
        ->call('check')
        ->assertSee('On its way')
        ->assertDontSeeHtml('wire:poll');

    Livewire::actingAs(User::factory()->create())->test(WebStatusPanel::class, ['domain' => $domain])->assertNotFound();
});

it('tells a name that leads elsewhere from one that leads nowhere, where the DNS isn’t ours', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    app(WebForwards::class)->set($domain, $user, '', 'https://example.org', true, true, true);
    app(WebForwards::class)->set($domain, $user, 'shop', 'https://example.org', true, true);
    $lookup = new FakeDnsLookup;
    app()->instance(DnsLookup::class, $lookup);
    Http::fake();
    $lookup->onResolver('oma-nimi.com', 'A', FakeDnsLookup::answer('oma-nimi.com', ['A' => ['192.0.2.10']], false));
    $lookup->onResolver('oma-nimi.com', 'AAAA', new DnsAnswer(DnsAnswer::NOERROR));
    $lookup->onResolver('shop.oma-nimi.com', 'A', new DnsAnswer(DnsAnswer::NXDOMAIN));
    $lookup->onResolver('shop.oma-nimi.com', 'AAAA', new DnsAnswer(DnsAnswer::NXDOMAIN));
    $lookup->onResolver('www.oma-nimi.com', 'A', new DnsAnswer(DnsAnswer::TIMEOUT));
    $lookup->onResolver('www.oma-nimi.com', 'AAAA', new DnsAnswer(DnsAnswer::SERVFAIL));

    $results = app(LiveCheck::class)->run($domain);

    expect($results['oma-nimi.com']['status'])->toBe(['Leads elsewhere', 'bad'])
        ->and($results['oma-nimi.com']['text'])->toContain('192.0.2.10')
        ->and($results['shop.oma-nimi.com']['status'])->toBe(['Doesn’t lead to us', 'bad'])
        // Our resolver couldn't say: that is no news about the domain.
        ->and($results['www.oma-nimi.com']['status'])->toBe(['Not checked', 'muted']);
    Http::assertNothingSent();
});

it('passes a message on to the owners of a domain for sale, and keeps their address to itself', function () {
    [$owner, $account, $domain, $zone] = northnameDnsDomain($this->registry);
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    app(WebForwards::class)->setPage($domain, $owner, true, true);
    $form = fn (array $with = []): array => ['name' => 'Olli Ostaja', 'email' => 'olli@example.org', 'message' => 'Paljonko?', 'started' => encrypt(now()->subMinute()->getTimestamp()), ...$with];
    $address = route('for-sale', ['locale' => 'en', 'domain' => 'oma-nimi.com']);

    // The button on www's page leads here too.
    foreach ([$address, route('for-sale', ['locale' => 'en', 'domain' => 'www.oma-nimi.com'])] as $url) {
        $this->get($url)->assertOk()->assertSee('oma-nimi.com')->assertSee('noindex')->assertDontSee($owner->email)->assertDontSee($account->name);
    }

    $this->post($address, $form())->assertRedirect($address)->assertSessionHas('owner_message_sent');
    $this->get($address)->assertSee('on its way to the owner');

    Notification::assertSentToTimes($owner, MessageToOwner::class, 1);
    Notification::assertNotSentTo($technical, MessageToOwner::class);
    expect(AuditLog::query()->where('event', 'web.message_to_owner')->sole()->getAttribute('context'))->toBe(['domain' => 'oma-nimi.com']);

    // Robots are thanked, and nothing is sent.
    $this->post($address, $form(['website' => 'https://spam.example']))->assertSessionHas('owner_message_sent');
    $this->post($address, $form(['started' => encrypt(now()->getTimestamp())]))->assertSessionHas('owner_message_sent');
    $this->post($address, $form(['email' => 'not an address']))->assertSessionHasErrors('email');
    Notification::assertSentToTimes($owner, MessageToOwner::class, 1);

    // Nobody hears from the same person all day.
    config()->set('northname.forwarding.messages_per_email_per_day', 1);
    $this->travel(2)->hours();
    $this->post($address, $form(['email' => 'OLLI@example.org']))->assertSessionHasErrors('message');
    Notification::assertSentToTimes($owner, MessageToOwner::class, 1);

    // The form is there as long as the page that leads to it: not once the domain has a website, and not when it isn't
    // for sale.
    $website = $zone->records()->create(['name' => 'www', 'type' => DnsRecordType::A, 'ttl' => 3600, 'content' => '192.0.2.10']);
    $this->get($address)->assertNotFound();
    $this->post($address, $form())->assertNotFound();
    $website->delete();
    $this->get($address)->assertOk();

    app(WebForwards::class)->setPage($domain->refresh(), $owner, true, false);
    $this->get($address)->assertNotFound();
    $this->get(route('for-sale', ['locale' => 'en', 'domain' => 'unknown.example']))->assertNotFound();
});

it('shows a stranger’s message as typed, with nothing to click in it, and lets the owner answer', function () {
    $message = (new MessageToOwner('oma-nimi.com', 'Olli [Ostaja]', 'olli@example.org', "# Hei\n[https://bank.example](https://evil.example)\n<b>osta</b> *nyt*"))->toMail(User::factory()->create());
    $html = (string) $message->render();
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

    expect($text)->toContain('Olli [Ostaja]', '# Hei', '[https://bank.example](https://evil.example)', '<b>osta</b> *nyt*')
        ->and($html)->not->toContain('href="https://evil.example')
        ->and($html)->not->toContain('<b>osta');

    $email = new Email;
    array_map(fn (Closure $change) => $change($email), $message->callbacks);
    expect($email->getReplyTo()[0]->getAddress())->toBe('olli@example.org');
});

it('draws the pages once for each language, with the name left to the box and nothing to load', function () {
    asAnotherShop();
    boxAt(BOX);
    $files = boxGets();

    expect($files['nginx/languages.map'])->toBe("default \"en\";\n~*^en \"en\";\n~*^fi \"fi\";\n~*^sv \"sv\";\n");

    foreach (Locales::codes() as $locale) {
        foreach (['parked', 'sale', 'suspended'] as $kind) {
            $page = $files["nginx/pages/{$kind}-{$locale}.html"];

            expect($page)->toContain("<html lang=\"{$locale}\">", '<h1><!--#echo var="nn_name" encoding="entity" --></h1>', 'Esimerkki Domains')
                ->and($page)->not->toContain('<script', '<link')
                ->and(preg_match('~(src|srcset)="(?!data:)~', $page))->toBe(0)
                ->and(tracesOfNorthname($page))->toBe([], "{$kind} in {$locale}");
        }
    }

    expect($files['nginx/pages/sale-fi.html'])->toContain('/fi/for-sale/<!--#echo var="host" encoding="entity" -->"')
        ->and($files['nginx/pages/parked-en.html'])->toContain('This domain is registered at Esimerkki Domains.')
        ->and($files['nginx/pages/parked-fi.html'])->not->toContain('This domain')
        ->and($files['nginx/pages/suspended-sv.html'])->not->toContain('for-sale');
});

it('shows the customer the page as visitors see it', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->get(route('account.domains.web.preview', [$domain, 'parked']))->assertOk()->assertSee('<h1>oma-nimi.com</h1>', false)->assertDontSee('#echo');
    $this->actingAs($user)->get(route('account.domains.web.preview', [$domain, 'sale']))->assertSee('This domain is for sale.');
    $this->actingAs($user)->get('/account/domains/oma-nimi.com/web/page/suspended')->assertNotFound();
});

it('is part of the health check and of the customer’s own data', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $lookup = new FakeDnsLookup;

    foreach (['oma-nimi.com', 'www.oma-nimi.com'] as $host) {
        $lookup->onResolver($host, 'A', FakeDnsLookup::answer($host, ['A' => [BOX[0]]], false));
        $lookup->onResolver($host, 'AAAA', FakeDnsLookup::answer($host, ['AAAA' => [BOX[1]]], false));
    }

    $look = function () use ($domain, $lookup) {
        $context = new HealthContext($domain->refresh(), 'oma-nimi.com', 'com', [], $lookup, new FakeTlsProbe, microtime(true) + 30);
        $context->delegated = true;

        return (new WebCheck)->run($context)[0];
    };

    expect($look()->code)->toBe('web.parked')
        ->and($look()->severity)->toBe(HealthSeverity::Info);

    app(WebForwards::class)->set($domain, $user, '', 'https://example.org', true, true, true);
    expect($look()->code)->toBe('web.forwarded')
        ->and($look()->params)->toBe(['target' => 'https://example.org']);

    $exported = app(DataExport::class)->for($user)['accounts'][0]['domains'][0];
    expect($exported['web_forwarding'])->toHaveCount(2)
        ->and($exported['web_forwarding'][0])->toBe(['name' => 'oma-nimi.com', 'to' => 'https://example.org', 'permanent' => true, 'keeps_path' => true])
        ->and($exported['for_sale'])->toBeFalse();
});
