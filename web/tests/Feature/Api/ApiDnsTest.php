<?php

use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\RegistryOperation;
use Illuminate\Support\Facades\Notification;

/*
 * P74: zones, records, templates and history through the customer API. The rules are P41's, P63's and P64's own.
 */

beforeEach(function () {
    Notification::fake();
    apiWorld();
    $this->records = '/zones/oma-nimi.com/records';
});

it('adds, changes and removes records, read as people write them', function () {
    $made = callApi('POST', $this->records, ['name' => 'WWW', 'type' => 'AAAA', 'value' => '2001:0db8:0000::1'])->assertCreated()->json('data');
    expect($made)->toMatchArray(['name' => 'www', 'type' => 'AAAA', 'value' => '2001:db8::1', 'ttl' => 3600]);

    $changed = callApi('PUT', "{$this->records}/{$made['id']}", ['name' => 'www.oma-nimi.com', 'type' => 'CNAME', 'value' => 'shop.example.net', 'ttl' => 300])->assertOk()->json('data');
    expect($changed)->toBe(['id' => $made['id'], 'name' => 'www', 'type' => 'CNAME', 'value' => 'shop.example.net.', 'ttl' => 300])
        // What it answers can be sent back as it is.
        ->and(callApi('PUT', "{$this->records}/{$made['id']}", array_diff_key($changed, ['id' => 0]))->json('data'))->toBe($changed)
        ->and(callApi('GET', "{$this->records}/{$made['id']}")->json('data'))->toBe($changed);

    // A text keeps its quotes, and they aren't doubled when it comes back.
    $text = callApi('GET', "{$this->records}?type=TXT&name=_dmarc")->json('data.0');
    expect($text['value'])->toBe('"v=DMARC1; p=reject;"')
        ->and(callApi('PUT', "{$this->records}/{$text['id']}", array_diff_key($text, ['id' => 0]))->json('data.value'))->toBe($text['value']);

    expect(callApi('DELETE', "{$this->records}/{$made['id']}")->assertOk()->json('data'))->toBe($changed);
    callApi('GET', "{$this->records}/{$made['id']}")->assertNotFound();
    callApi('DELETE', "{$this->records}/{$made['id']}")->assertNotFound();
});

it('lists records by type and name', function () {
    $of = fn (string $query): array => array_map(fn (array $record): string => "{$record['name']} {$record['type']}", callApi('GET', $this->records.$query)->json('data'));

    expect($of('?type=TXT'))->toEqualCanonicalizing(['_dmarc TXT', '@ TXT'])
        ->and($of('?name=@'))->toBe(['@ MX', '@ TXT'])
        ->and($of('?name=oma-nimi.com&type=MX'))->toBe(['@ MX'])
        ->and($of('?name=ei-ole'))->toBe([])
        ->and(callApi('GET', "{$this->records}?name=".rawurlencode('väli lyönti'))->assertUnprocessable()->json('error.fields'))->toHaveKey('name');
});

it('says which part of a record is wrong, and which one it doesn’t go with', function () {
    $refused = fn (array $record): array => callApi('POST', $this->records, $record + ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->json('error');

    expect($refused(['value' => '203.0.113'])['fields'])->toBe(['value' => ['203.0.113 is not an IPv4 address, such as 192.0.2.1.']])
        ->and($refused(['name' => 'www.muu.fi.'])['fields'])->toHaveKey('name')
        ->and($refused(['type' => 'PTR'])['fields'])->toBe(['type' => ['It has to be one of: A, AAAA, CNAME, MX, TXT, SRV, CAA, NS, TLSA.']])
        ->and($refused(['ttl' => 17])['fields'])->toHaveKey('ttl')
        ->and($refused(['name' => '_dmarc', 'type' => 'CNAME', 'value' => 'a.example.net'])['code'])->toBe('record_conflict')
        ->and($refused(['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 include:a.example.net -all'])['code'])->toBe('record_conflict');

    config()->set('northname.dns.max_records', 3);
    expect($refused([])['code'])->toBe('too_many_records')
        ->and(DnsRecord::query()->count())->toBe(3);
});

it('hosts a domain’s DNS, and stops once nothing uses it', function () {
    expect(callApi('GET', '/zones/oma-nimi.com')->json('data'))->toBe([
        'domain' => 'oma-nimi.com', 'status' => 'published', 'in_use' => true, 'nameservers' => ['ns1.northname.example', 'ns2.northname.example'], 'dnssec' => 'off', 'records' => 3,
    ])->and(callApi('DELETE', '/zones/oma-nimi.com')->assertConflict()->json('error.code'))->toBe('zone_in_use');

    $second = Domain::factory()->for($this->account)->for($this->domain->tld)->create(['name' => 'toinen.com', 'unicode_name' => 'toinen.com']);
    callApi('GET', '/zones/toinen.com')->assertNotFound();
    expect(callApi('POST', '/zones', ['domain' => 'Toinen.com'])->assertCreated()->json('data'))->toMatchArray(['domain' => 'toinen.com', 'in_use' => false, 'records' => 3]);
    callApi('POST', '/zones', ['domain' => 'toinen.com'])->assertOk();
    expect(callApi('GET', '/zones')->json('data.*.domain'))->toBe(['oma-nimi.com', 'toinen.com'])
        ->and(callApi('DELETE', '/zones/toinen.com')->assertAccepted()->json('data.status'))->toBe('deleting')
        ->and(DnsZone::query()->where('name', 'toinen.com')->exists())->toBeFalse();

    $second->update(['status' => DomainStatus::Expired]);
    expect(callApi('POST', '/zones', ['domain' => 'toinen.com'])->json('error.code'))->toBe('domain_not_active');
});

it('switches DNSSEC on and off', function () {
    nameserversServeKeyOf(null);

    expect(callApi('PUT', '/zones/oma-nimi.com/dnssec', ['on' => false])->assertOk()->json('data.dnssec'))->toBe('off')
        ->and(callApi('PUT', '/zones/oma-nimi.com/dnssec', ['on' => true])->assertAccepted()->json('data.dnssec'))->toBe('signing')
        ->and(callApi('PUT', '/zones/oma-nimi.com/dnssec', ['on' => true])->assertOk()->json('data.dnssec'))->toBe('signing');

    $this->zone->refresh()->update(['dnssec_state' => 'publishing']);
    expect(callApi('PUT', '/zones/oma-nimi.com/dnssec', ['on' => false])->assertConflict()->json('error.code'))->toBe('change_pending');

    $this->zone->update(['dnssec_state' => 'off']);
    $this->domain->nameservers()->delete();
    expect(callApi('PUT', '/zones/oma-nimi.com/dnssec', ['on' => true])->assertConflict()->json('error.code'))->toBe('refused');
    $this->domain->tld->update(['supports_dnssec' => false]);
    expect(callApi('PUT', '/zones/oma-nimi.com/dnssec', ['on' => true])->assertConflict()->json('error.code'))->toBe('dnssec_not_supported')
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::AddDs->value)->exists())->toBeFalse();
});

it('shows what a template would do, does exactly that, and undoes it', function () {
    $template = callApi('GET', '/dns-templates/google-workspace')->json('data');
    expect($template)->toMatchArray(['id' => 'google-workspace', 'name' => 'Google Workspace', 'category' => 'email', 'needs_host' => false])
        ->and(collect(callApi('GET', '/dns-templates')->json('data'))->firstWhere('id', 'google-workspace'))->toBe($template);

    $apply = fn (array $body) => callApi('POST', '/zones/oma-nimi.com/templates/google-workspace', $body);
    $preview = $apply(['preview' => true])->assertOk()->json('data');
    expect($preview)->toMatchArray(['applied' => false, 'change_id' => null])
        ->and($preview['added'])->toContain(['name' => '@', 'type' => 'MX', 'value' => '1 smtp.google.com.', 'ttl' => 3600])
        ->and($preview['removed'])->toContain(['name' => '@', 'type' => 'MX', 'value' => '0 .', 'ttl' => 3600])
        ->and(DnsRecord::query()->where('type', 'MX')->sole()->content)->toBe('0 .');

    // Something changed in between: what was agreed to isn't what would happen now.
    $extra = callApi('POST', $this->records, ['name' => '@', 'type' => 'TXT', 'value' => 'muu'])->json('data.id');
    DnsRecord::query()->where('type', 'MX')->sole()->update(['ttl' => 300]);
    expect($apply(['fingerprint' => $preview['fingerprint']])->assertConflict()->json('error.code'))->toBe('zone_changed');

    $applied = $apply([])->assertOk()->json('data');
    expect($applied['applied'])->toBeTrue()
        ->and($applied['added'])->toBe($preview['added'])
        ->and($apply([])->assertConflict()->json('error.code'))->toBe('nothing_to_change');

    $change = callApi('GET', '/zones/oma-nimi.com/history')->json('data.0');
    expect($change)->toMatchArray(['id' => $applied['change_id'], 'kind' => 'template_applied', 'service' => 'Google Workspace', 'by' => $this->user->name, 'undone' => false, 'undoes' => null]);

    $undone = callApi('POST', "/zones/oma-nimi.com/history/{$change['id']}/undo")->assertOk()->json('data');
    expect($undone)->toMatchArray(['kind' => 'template_undone', 'undoes' => $change['id'], 'removed' => $change['added'], 'added' => $change['removed']])
        ->and(callApi('POST', "/zones/oma-nimi.com/history/{$change['id']}/undo")->assertConflict()->json('error.code'))->toBe('cannot_undo')
        ->and(callApi('GET', '/zones/oma-nimi.com/history')->json('data.1.undone'))->toBeTrue()
        ->and(callApi('GET', "{$this->records}/{$extra}")->json('data.value'))->toBe('"muu"');
});

it('says what a template lacks, by the name of its variable', function () {
    $apply = fn (string $template, array $body) => callApi('POST', "/zones/oma-nimi.com/templates/{$template}", $body);

    expect($apply('google-workspace', ['values' => ['tuntematon' => 'x']])->assertUnprocessable()->json('error.fields'))->toBe(['values.tuntematon' => ['The template has no such variable.']])
        ->and($apply('google-workspace', ['values' => ['dkim' => 5]])->assertUnprocessable()->json('error.fields'))->toHaveKey('values.dkim')
        ->and($apply('google-workspace', ['host' => 'ei kelpaa'])->assertUnprocessable()->json('error.fields'))->toHaveKey('host');
    $apply('ei-ole', [])->assertNotFound();

    $needy = collect(callApi('GET', '/dns-templates')->json('data'))->first(fn (array $template): bool => array_any($template['variables'], fn (array $variable): bool => ! $variable['optional']));
    $missing = array_find($needy['variables'], fn (array $variable): bool => ! $variable['optional'])['name'];
    expect($apply($needy['id'], $needy['needs_host'] ? ['host' => 'www'] : [])->assertUnprocessable()->json('error.fields'))->toHaveKey("values.{$missing}");
});

it('keeps to itself who changed a zone before it came here, and finds no other zone’s changes', function () {
    $change = DnsZoneChange::query()->sole();
    $change->forceFill(['before_move' => true, 'user_id' => $this->user->id])->save();
    expect(callApi('GET', '/zones/oma-nimi.com/history')->json('data.0.by'))->toBeNull();

    [, , , $other] = northnameDnsDomain($this->registry, 'muiden.com');
    $theirs = $other->changes()->firstOrFail()->getAttribute('uuid');
    callApi('POST', "/zones/oma-nimi.com/history/{$theirs}/undo")->assertNotFound();
    callApi('POST', '/zones/oma-nimi.com/history/jotain/undo')->assertNotFound();
    callApi('GET', "{$this->records}/{$other->records()->firstOrFail()->id}")->assertNotFound();
});
