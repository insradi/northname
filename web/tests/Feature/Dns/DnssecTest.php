<?php

use App\Dns\DnsError;
use App\Dns\Fake\FakeDnsProvider;
use App\Enums\DnssecState;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\DnsZone;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\User;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
});

/**
 * Switches DNSSEC on for the zone through the page, as its owner would.
 */
function switchDnssec(User $user, DnsZone $zone, bool $on): void
{
    test()->actingAs($user)
        ->put(route('account.domains.dns.dnssec', $zone->domain()->firstOrFail()), ['on' => $on ? 1 : 0])
        ->assertSessionHasNoErrors();
}

it('signs the zone, sends the DS record only once ns1 and ns2 serve the key and an hour has passed, and is on once the registry has it', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $key = FakeDnsProvider::keyFor('oma-nimi.com');
    nameserversServeKeyOf('oma-nimi.com');

    switchDnssec($user, $zone, true);

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Signing)
        ->and($zone->getAttribute('dnssec'))->toBeTrue()
        ->and($this->dns->isSigned('oma-nimi.com'))->toBeTrue()
        ->and($zone->key()?->ds->equals($key->ds))->toBeTrue()
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::AddDs->value)->count())->toBe(0);

    // Not before the hour is up, whatever the nameservers say.
    $this->travel(30)->minutes();
    $this->artisan('dns:dnssec')->assertSuccessful();

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Signing);

    $this->travel(31)->minutes();
    $this->artisan('dns:dnssec')->assertSuccessful();

    $operation = clientAreaOperation(RegistryOperationType::AddDs);

    expect($operation->getAttribute('request'))->toBe($key->ds->toRequest())
        ->and($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($zone->refresh()->dnssec_state)->toBe(DnssecState::Publishing)
        ->and($domain->dsRecords()->sole()->digest)->toBe($key->ds->digest)
        ->and($this->registry->callCount('addDs'))->toBe(1);

    Process::assertRan(fn ($process): bool => in_array('@192.0.34.125', (array) $process->command, true));
    Process::assertRan(fn ($process): bool => in_array('@192.0.34.126', (array) $process->command, true));

    $this->artisan('dns:dnssec')->assertSuccessful();

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::On)
        ->and(AuditLog::query()->where('event', 'dns.dnssec_on')->exists())->toBeTrue();

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertSee('DNSSEC is on: the zone is signed and the registry publishes its DS record.')
        ->assertSee($key->ds->digest);
});

it('keeps waiting while the nameservers don’t serve the key, and tells staff once when it has taken too long', function () {
    $staff = User::factory()->staff()->create();
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    nameserversServeKeyOf(null);

    switchDnssec($user, $zone, true);
    $this->travel(2)->hours();
    $this->artisan('dns:dnssec')->assertSuccessful();

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Signing)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::AddDs->value)->count())->toBe(0);

    Notification::assertNothingSentTo($staff);

    $this->travel(5)->hours();
    $this->artisan('dns:dnssec')->assertSuccessful();
    $this->artisan('dns:dnssec')->assertSuccessful();

    Notification::assertSentToTimes($staff, DatabaseNotification::class, 1);

    // Once they do, it goes on.
    nameserversServeKeyOf('oma-nimi.com');
    $this->artisan('dns:dnssec')->assertSuccessful();

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Publishing);
});

it('refuses DNSSEC for a domain that doesn’t use Northname DNS, still has another DS record, or an ending without DNSSEC', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $domain->nameservers()->delete();

    $this->actingAs($user)->put(route('account.domains.dns.dnssec', $domain), ['on' => 1])
        ->assertSessionHasErrorsIn('dnssec', ['on']);

    [$other, , $signedElsewhere, $second] = northnameDnsDomain($this->registry, 'toinen.com');
    $signedElsewhere->dsRecords()->create(['key_tag' => 2371, 'algorithm' => 13, 'digest_type' => 2, 'digest' => str_repeat('ab', 32)]);

    $this->actingAs($other)->put(route('account.domains.dns.dnssec', $signedElsewhere), ['on' => 1])
        ->assertSessionHasErrorsIn('dnssec', ['on']);

    Tld::query()->where('name', 'com')->update(['supports_dnssec' => false]);
    [$third, , $unsupported] = northnameDnsDomain($this->registry, 'kolmas.com');

    $this->actingAs($third)->get(route('account.domains.dns', $unsupported))->assertSee('DNSSEC is not available for this ending.');
    $this->actingAs($third)->put(route('account.domains.dns.dnssec', $unsupported), ['on' => 1])
        ->assertSessionHasErrorsIn('dnssec', ['on']);

    expect(DnsZone::query()->where('dnssec_state', '!=', DnssecState::Off->value)->count())->toBe(0)
        ->and($zone->refresh()->getAttribute('dnssec'))->toBeFalse()
        ->and($second->refresh()->getAttribute('dnssec'))->toBeFalse()
        ->and($this->dns->callCount('sign'))->toBe(0);
});

it('keeps the nameservers and the DS record where they are while DNSSEC is on', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    nameserversServeKeyOf('oma-nimi.com');
    switchDnssec($user, $zone, true);
    $this->travel(61)->minutes();
    $this->artisan('dns:dnssec');
    $this->artisan('dns:dnssec');

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::On);

    $this->actingAs($user)->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.example.net\nns2.example.net"])
        ->assertSessionHasErrorsIn('nameservers', ['nameservers']);

    expect(session('errors')->getBag('nameservers')->first('nameservers'))->toContain('Switch it off on the DNS page first');

    $this->actingAs($user)->delete(route('account.domains.ds.destroy', [$domain, $domain->dsRecords()->sole()]))
        ->assertSessionHasErrorsIn('dsRemove', ['ds']);

    $this->actingAs($user)->delete(route('account.domains.dns.destroy', $domain))
        ->assertSessionHasErrorsIn('dnsZoneDelete', ['zone']);

    expect(RegistryOperation::query()->where('type', RegistryOperationType::SetNameservers->value)->count())->toBe(0)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::RemoveDs->value)->count())->toBe(0)
        ->and($domain->dsRecords()->count())->toBe(1);
});

it('switches DNSSEC off in the safe order: the DS record goes, resolvers get two days, then the zone is unsigned', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $key = FakeDnsProvider::keyFor('oma-nimi.com');
    nameserversServeKeyOf('oma-nimi.com');
    switchDnssec($user, $zone, true);
    $this->travel(61)->minutes();
    $this->artisan('dns:dnssec');
    $this->artisan('dns:dnssec');

    switchDnssec($user, $zone, false);

    $removal = clientAreaOperation(RegistryOperationType::RemoveDs);

    expect($removal->getAttribute('request'))->toBe($key->ds->toRequest())
        ->and($removal->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->dsRecords()->count())->toBe(0)
        ->and($zone->refresh()->dnssec_state)->toBe(DnssecState::Unpublishing)
        ->and($this->dns->isSigned('oma-nimi.com'))->toBeTrue();

    $this->travel(47)->hours();
    $this->artisan('dns:dnssec');

    expect($this->dns->isSigned('oma-nimi.com'))->toBeTrue();

    $this->travel(2)->hours();
    $this->artisan('dns:dnssec');

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Off)
        ->and($zone->getAttribute('dnssec'))->toBeFalse()
        ->and($zone->key())->toBeNull()
        ->and($this->dns->isSigned('oma-nimi.com'))->toBeFalse()
        ->and(AuditLog::query()->where('event', 'dns.dnssec_off')->exists())->toBeTrue();

    // Now the domain may leave.
    $this->actingAs($user)->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.example.net\nns2.example.net"])
        ->assertSessionHasNoErrors();
});

it('unsigns at once when no DS record was ever sent', function () {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    nameserversServeKeyOf('oma-nimi.com');

    switchDnssec($user, $zone, true);
    switchDnssec($user, $zone, false);

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Off)
        ->and($this->dns->isSigned('oma-nimi.com'))->toBeFalse()
        ->and(RegistryOperation::query()->whereIn('type', [RegistryOperationType::AddDs->value, RegistryOperationType::RemoveDs->value])->count())->toBe(0);
});

it('leaves the zone signed when the registry refuses the DS record, tells staff, and lets the customer try again', function () {
    $staff = User::factory()->staff()->create();
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    nameserversServeKeyOf('oma-nimi.com');
    $this->registry->failNext('addDs', RegistryError::permanent(RegistryError::INVALID_REQUEST, 'The registry refused the key.'));

    switchDnssec($user, $zone, true);
    $this->travel(61)->minutes();
    $this->artisan('dns:dnssec');
    $this->artisan('dns:dnssec');

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Failed)
        ->and($zone->getAttribute('dnssec_problem'))->toBe(DnsZone::PROBLEM_PUBLISH_FAILED)
        ->and($this->dns->isSigned('oma-nimi.com'))->toBeTrue()
        ->and($domain->dsRecords()->count())->toBe(0);

    Notification::assertSentTo($staff, DatabaseNotification::class);

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertSee('The registry did not take the DS record')
        ->assertSee('Try again');

    switchDnssec($user, $zone, true);
    $this->artisan('dns:dnssec');
    $this->artisan('dns:dnssec');

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::On)
        ->and($domain->dsRecords()->count())->toBe(1)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::AddDs->value)->count())->toBe(2);
});

it('keeps DNSSEC on and tells staff when the registry doesn’t remove the DS record', function () {
    $staff = User::factory()->staff()->create();
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    nameserversServeKeyOf('oma-nimi.com');
    switchDnssec($user, $zone, true);
    $this->travel(61)->minutes();
    $this->artisan('dns:dnssec');
    $this->artisan('dns:dnssec');

    $this->registry->failNext('removeDs', RegistryError::permanent(RegistryError::INVALID_REQUEST, 'The registry refused.'));
    switchDnssec($user, $zone, false);

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::On)
        ->and($zone->getAttribute('dnssec_problem'))->toBe(DnsZone::PROBLEM_REMOVE_FAILED)
        ->and($this->dns->isSigned('oma-nimi.com'))->toBeTrue();

    Notification::assertSentTo($staff, DatabaseNotification::class);

    $this->actingAs($user)->get(route('account.domains.dns', $domain))->assertSee('The registry did not remove the DS record');
});

it('tries the provider again later when it doesn’t answer while signing', function () {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    nameserversServeKeyOf('oma-nimi.com');
    $this->dns->failNext('sign', DnsError::retryable(DnsError::UNREACHABLE, 'PowerDNS did not answer.'));

    switchDnssec($user, $zone, true);

    expect($zone->refresh()->dnssec_state)->toBe(DnssecState::Signing)
        ->and($this->dns->isSigned('oma-nimi.com'))->toBeFalse();

    $this->artisan('dns:dnssec');

    expect($this->dns->isSigned('oma-nimi.com'))->toBeTrue();
});

it('gives OVH the key itself, which OVH needs instead of the DS record', function () {
    Tld::factory()->create(['name' => 'ovh', 'backend' => 'ovh']);
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry, 'avain.ovh');
    $key = FakeDnsProvider::keyFor('avain.ovh');
    nameserversServeKeyOf('avain.ovh');

    switchDnssec($user, $zone, true);
    $this->travel(61)->minutes();
    $this->artisan('dns:dnssec');

    $operation = clientAreaOperation(RegistryOperationType::AddDs);

    expect($operation->backend->value)->toBe('ovh')
        ->and($operation->getAttribute('request')['dnskey'] ?? null)->toBe($key->dnskey->toArray());
});
