<?php

use App\Enums\AccountRole;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Registry\BackendManager;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

it('shows a domain as its registry record, only to members of its account', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $domain->nameservers()->create(['hostname' => 'ns1.northname.example', 'position' => 1]);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('Registry record')
        ->assertSee('oma-nimi.com')
        ->assertSee('ns1.northname.example')
        ->assertSee('class="whois"', false);

    // Another customer's domain is not found at all, and staff never use the client area.
    $this->actingAs(User::factory()->create())->get(route('account.domains.show', $domain))->assertNotFound();
    $this->actingAs(User::factory()->staff()->create())->get(route('account.domains.show', $domain))->assertForbidden();
});

it('changes nameservers through a queued registry operation', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)
        ->put(route('account.domains.nameservers', $domain), ['nameservers' => "NS1.oma-nimi.com 192.0.34.125\n\nns2.example.net."])
        ->assertRedirect(route('account.domains.show', $domain))
        ->assertSessionHas('status');

    $operation = clientAreaOperation(RegistryOperationType::SetNameservers);

    expect($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->getAttribute('request'))->toBe(['nameservers' => [
            ['hostname' => 'ns1.oma-nimi.com', 'addresses' => ['192.0.34.125']],
            ['hostname' => 'ns2.example.net', 'addresses' => []],
        ]])
        ->and($this->registry->callCount('setNameservers'))->toBe(1)
        ->and($domain->nameservers()->pluck('hostname')->all())->toBe(['ns1.oma-nimi.com', 'ns2.example.net'])
        ->and($domain->nameservers()->value('ipv4'))->toBe('192.0.34.125')
        ->and(AuditLog::query()->where('event', 'domain.nameservers_requested')->where('user_id', $user->id)->exists())->toBeTrue();

    // The same list again is not sent to the registry a second time.
    $this->actingAs($user)
        ->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.oma-nimi.com 192.0.34.125\nns2.example.net"])
        ->assertSessionHasErrorsIn('nameservers', ['nameservers']);

    expect($this->registry->callCount('setNameservers'))->toBe(1);
});

it('explains a nameserver mistake next to the form and sends nothing', function (string $input, string $problem) {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)
        ->from(route('account.domains.show', $domain))
        ->put(route('account.domains.nameservers', $domain), ['nameservers' => $input])
        ->assertRedirect(route('account.domains.show', $domain))
        ->assertSessionHasErrorsIn('nameservers', ['nameservers']);

    expect(session('errors')->getBag('nameservers')->first('nameservers'))->toContain($problem)
        ->and(RegistryOperation::query()->count())->toBe(0);
})->with([
    'only one' => ['ns1.example.net', 'at least two'],
    'too many' => [implode("\n", array_map(fn (int $n): string => "ns{$n}.example.net", range(1, 14))), 'at most 13'],
    'not a name' => ["ns1.example.net\n-huono-.example.net", 'is not a nameserver name'],
    'an address instead of a name' => ["192.0.34.125\nns2.example.net", 'is not a nameserver name'],
    'twice' => ["ns1.example.net\nNS1.example.net", 'listed twice'],
    'glue missing' => ["ns1.oma-nimi.com\nns2.example.net", 'write its IP address'],
    'private glue' => ["ns1.oma-nimi.com 10.0.0.1\nns2.example.net", 'not a public IP address'],
    'documentation glue' => ["ns1.oma-nimi.com 192.0.2.1\nns2.example.net", 'not a public IP address'],
    'glue outside' => ["ns1.example.net 192.0.34.125\nns2.example.net", 'Only nameservers inside'],
]);

it('lets owners and technical members change a domain, but not billing members', function () {
    [$technical, , $domain] = clientAreaDomain($this->registry, role: AccountRole::Technical);

    $this->actingAs($technical)
        ->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.example.net\nns2.example.net"])
        ->assertSessionHasNoErrors();

    [$billing, , $other] = clientAreaDomain($this->registry, 'laskutus.com', AccountRole::Billing);

    $this->actingAs($billing)->get(route('account.domains.show', $other))
        ->assertOk()
        ->assertSee('Only the account’s owners and technical members can do this.')
        ->assertDontSee('Save nameservers');

    $this->actingAs($billing)
        ->put(route('account.domains.nameservers', $other), ['nameservers' => "ns1.example.net\nns2.example.net"])
        ->assertSessionHasErrorsIn('nameservers', ['nameservers']);

    expect(RegistryOperation::query()->where('domain_id', $other->id)->count())->toBe(0);
});

it('waits until a change is done before taking another of the same kind, and never changes an inactive domain', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    RegistryOperation::factory()->create([
        'domain_id' => $domain->id,
        'type' => RegistryOperationType::SetNameservers,
        'status' => RegistryOperationStatus::Waiting,
    ]);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertSee('A nameserver change is on its way to the registry.');

    $this->actingAs($user)
        ->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.example.net\nns2.example.net"])
        ->assertSessionHasErrorsIn('nameservers', ['nameservers']);

    [$other, , $expired] = clientAreaDomain($this->registry, 'vanha.com');
    $expired->update(['status' => 'expired']);

    $this->actingAs($other)
        ->put(route('account.domains.lock', $expired), ['locked' => 0])
        ->assertSessionHasErrorsIn('lock', ['locked']);

    expect($this->registry->callCount('setNameservers'))->toBe(0)
        ->and($this->registry->callCount('setLock'))->toBe(0);
});

it('adds and removes a DS record through registry operations, one at a time where the registry keeps one', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $digest = str_repeat('ab12', 16);

    $this->actingAs($user)
        ->post(route('account.domains.ds.store', $domain), ['key_tag' => '2371', 'algorithm' => '13', 'digest_type' => '2', 'digest' => strtoupper(chunk_split($digest, 16, ' '))])
        ->assertRedirect(route('account.domains.show', $domain));

    $record = $domain->dsRecords()->sole();

    expect(clientAreaOperation(RegistryOperationType::AddDs)->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($record->key_tag)->toBe(2371)
        ->and($record->digest)->toBe($digest)
        ->and($this->registry->callCount('addDs'))->toBe(1);

    // Dynadot keeps one DS record per domain, so a second one is refused before it replaces the first.
    $this->actingAs($user)
        ->post(route('account.domains.ds.store', $domain), ['key_tag' => '999', 'algorithm' => '13', 'digest_type' => '2', 'digest' => str_repeat('cd34', 16)])
        ->assertSessionHasErrorsIn('ds', ['digest']);

    $this->actingAs($user)
        ->delete(route('account.domains.ds.destroy', [$domain, $record]))
        ->assertRedirect(route('account.domains.show', $domain));

    expect(clientAreaOperation(RegistryOperationType::RemoveDs)->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->dsRecords()->count())->toBe(0)
        ->and(AuditLog::query()->whereIn('event', ['domain.ds_add_requested', 'domain.ds_remove_requested'])->count())->toBe(2);
});

it('checks a DS record before the registry sees it', function (array $input, string $field) {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)
        ->post(route('account.domains.ds.store', $domain), [...['key_tag' => '2371', 'algorithm' => '13', 'digest_type' => '2', 'digest' => str_repeat('ab12', 16)], ...$input])
        ->assertSessionHasErrorsIn('ds', [$field]);

    expect(RegistryOperation::query()->count())->toBe(0);
})->with([
    'digest too short' => [['digest' => 'ab12'], 'digest'],
    'SHA-384 digest of SHA-256 length' => [['digest_type' => '4'], 'digest'],
    'not hexadecimal' => [['digest' => str_repeat('zz', 32)], 'digest'],
    'unknown algorithm' => [['algorithm' => '5'], 'algorithm'],
    'key tag out of range' => [['key_tag' => '70000'], 'key_tag'],
]);

it('offers no DNSSEC for an ending without it', function () {
    [$user, , $domain] = clientAreaDomain($this->registry, 'oma.ax');

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertSee('DNSSEC is not available for this ending.')
        ->assertDontSee('Add DS record');

    $this->actingAs($user)
        ->post(route('account.domains.ds.store', $domain), ['key_tag' => '2371', 'algorithm' => '13', 'digest_type' => '2', 'digest' => str_repeat('ab12', 16)])
        ->assertSessionHasErrorsIn('ds', ['digest']);
});

it('unlocks a domain for transfer and locks it again', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->put(route('account.domains.lock', $domain), ['locked' => 0])->assertSessionHasNoErrors();

    expect($domain->fresh()->transfer_lock)->toBeFalse()
        ->and(clientAreaOperation(RegistryOperationType::SetLock)->getAttribute('request'))->toBe(['locked' => false]);

    // Unlocking what is already unlocked is not sent again.
    $this->actingAs($user)->put(route('account.domains.lock', $domain), ['locked' => 0])->assertSessionHasErrorsIn('lock', ['locked']);

    $this->actingAs($user)->put(route('account.domains.lock', $domain), ['locked' => 1])->assertSessionHasNoErrors();

    expect($domain->fresh()->transfer_lock)->toBeTrue()
        ->and($this->registry->callCount('setLock'))->toBe(2);
});

it('gets a transfer code from the registry and shows it only to someone who types the password again', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->post(route('account.domains.transfer-code', $domain))->assertRedirect(route('account.domains.show', $domain));

    expect(clientAreaOperation(RegistryOperationType::AuthCode)->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()->auth_code)->toBe('SALAINEN-KOODI-123');

    // The domain page never has the code on it, only the way to see it.
    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('Show the code')
        ->assertDontSee('SALAINEN-KOODI-123');

    $this->actingAs($user)
        ->post(route('account.domains.transfer-code.show', $domain), ['password' => 'wrong-password'])
        ->assertSessionHasErrorsIn('transferCode', ['password']);

    expect(AuditLog::query()->where('event', 'domain.auth_code_shown')->exists())->toBeFalse();

    $response = $this->actingAs($user)
        ->post(route('account.domains.transfer-code.show', $domain), ['password' => 'password'])
        ->assertOk()
        ->assertSee('SALAINEN-KOODI-123')
        ->assertSessionMissing('code');

    // Never kept by a browser or proxy cache.
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(AuditLog::query()->where('event', 'domain.auth_code_shown')->where('user_id', $user->id)->count())->toBe(1);
});

it('asks for the authenticator code too when two-factor authentication is on', function () {
    [, $account, $domain] = clientAreaDomain($this->registry);
    $user = customerWithTwoFactor();
    $account->users()->attach($user->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($user)->post(route('account.domains.transfer-code', $domain));

    $this->actingAs($user)
        ->post(route('account.domains.transfer-code.show', $domain), ['password' => 'password'])
        ->assertSessionHasErrorsIn('transferCode', ['password']);

    $this->actingAs($user)
        ->post(route('account.domains.transfer-code.show', $domain), ['password' => 'password', 'code' => currentTwoFactorCode($user)])
        ->assertOk()
        ->assertSee('SALAINEN-KOODI-123');
});

it('keeps a frozen account’s domains locked and gives them no transfer code', function () {
    [$user, , $domain] = clientAreaDomain($this->registry, account: ['frozen_at' => now()]);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertSee('This account is frozen', false);

    $this->actingAs($user)->put(route('account.domains.lock', $domain), ['locked' => 0])->assertSessionHasErrorsIn('lock', ['locked']);
    $this->actingAs($user)->post(route('account.domains.transfer-code', $domain))->assertSessionHasErrorsIn('transferCode', ['request']);

    expect(RegistryOperation::query()->count())->toBe(0);
});

it('moves a .fi domain with a transfer key, and cancelling the key locks it again', function () {
    [$user, , $domain] = clientAreaDomain($this->registry, 'oma-nimi.fi');

    // A .fi domain has no lock of its own to open.
    $this->actingAs($user)->put(route('account.domains.lock', $domain), ['locked' => 0])->assertSessionHasErrorsIn('lock', ['locked']);

    $this->actingAs($user)->post(route('account.domains.transfer-code', $domain))->assertSessionHasNoErrors();
    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertSee('Cancel the transfer key');

    $this->actingAs($user)->put(route('account.domains.lock', $domain), ['locked' => 1])->assertSessionHasNoErrors();

    expect(clientAreaOperation(RegistryOperationType::SetLock)->getAttribute('request'))->toBe(['locked' => true]);

    // The old key is gone, so there is nothing to show until a new one is asked for.
    $this->actingAs($user)
        ->post(route('account.domains.transfer-code.show', $domain), ['password' => 'password'])
        ->assertSessionHasErrorsIn('transferCode', ['password']);

    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertSee('Ask for a transfer key');
});

it('switches automatic renewal for owners and billing members only', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->put(route('account.domains.auto-renew', $domain), ['auto_renew' => 0])
        ->assertRedirect(route('account.domains.show', $domain));

    expect($domain->fresh()->auto_renew)->toBeFalse()
        ->and(AuditLog::query()->where('event', 'domain.auto_renew_changed')->count())->toBe(1);

    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($technical)->put(route('account.domains.auto-renew', $domain), ['auto_renew' => 1])
        ->assertSessionHasErrorsIn('autoRenew', ['auto_renew']);

    expect($domain->fresh()->auto_renew)->toBeFalse();
});

it('shows a transfer to Northname while it is on its way', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $domain->update(['status' => 'transfer_pending']);
    RegistryOperation::factory()->create([
        'domain_id' => $domain->id,
        'type' => RegistryOperationType::Transfer,
        'status' => RegistryOperationStatus::Succeeded,
        'finished_at' => now(),
    ]);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('Moving to Northname')
        ->assertSee('The transfer started', false);
});
