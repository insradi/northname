<?php

use App\Enums\AccountRole;
use App\Enums\ApiScope;
use App\Enums\DelayedChangeStatus;
use App\Enums\DomainStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Registry\RegistryError;
use App\Security\ChangeDelay;
use App\Security\SecurityAlerts;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
 * P74: domains and holders through the customer API. The rules are the client area's own (DomainActions, HolderDetails); here is
 * how they look to a program.
 */

beforeEach(function () {
    Notification::fake();
    apiWorld();
    // Only what a test names is changed: the domain's DNS is somewhere else.
    $this->elsewhere = function (): void {
        $this->zone->records()->delete();
        $this->zone->delete();
        $this->domain->nameservers()->delete();
        $this->domain->nameservers()->createMany([['hostname' => 'ns1.muualla.net', 'position' => 1], ['hostname' => 'ns2.muualla.net', 'position' => 2]]);
    };
});

it('shows a domain with everything one needs to go on', function () {
    $data = callApi('GET', '/domains/oma-nimi.com')->json('data');

    expect($data)->toMatchArray([
        'name' => 'oma-nimi.com', 'unicode_name' => 'oma-nimi.com', 'status' => 'active', 'suspended' => false, 'auto_renew' => true, 'locked' => true,
        'holder_hidden' => null, 'holder' => ['contact_id' => $this->holder->id, 'name' => 'Testi Oy'],
        'nameservers' => [['host' => 'ns1.northname.example', 'addresses' => []], ['host' => 'ns2.northname.example', 'addresses' => []]],
        'ds_records' => [], 'dns_zone' => true, 'renewal_prices' => [['years' => 1, 'price_cents' => 1199]], 'currency' => 'EUR', 'changes_under_way' => [],
    ])->and($data['expires_at'])->toBe($this->domain->expires_at->utc()->format('Y-m-d\TH:i:s\Z'));

    // Its name as people write it finds it too, and a .fi domain has no lock to speak of.
    $fi = Tld::query()->where('name', 'fi')->sole();
    $ascii = LocaleFormat::domainToAscii('hyvä.fi');
    Domain::factory()->for($this->account)->for($fi)->create(['name' => $ascii, 'unicode_name' => 'hyvä.fi']);
    expect(callApi('GET', '/domains/'.rawurlencode('Hyvä.fi'))->json('data'))->toMatchArray(['name' => $ascii, 'unicode_name' => 'hyvä.fi', 'locked' => null, 'holder' => null]);
});

it('finds domains by where they stand, by name and by when they expire', function () {
    foreach (['vanha.com' => DomainStatus::Expired, 'poissa.com' => DomainStatus::TransferredOut] as $name => $status) {
        Domain::factory()->for($this->account)->for($this->domain->tld)->create(['name' => $name, 'unicode_name' => $name, 'status' => $status, 'expires_at' => now()->subDay()]);
    }

    $names = fn (string $query): array => callApi('GET', "/domains{$query}")->json('data.*.name');

    expect($names(''))->toBe(['oma-nimi.com', 'vanha.com'])
        ->and($names('?status=transferred_out'))->toBe(['poissa.com'])
        ->and($names('?status=failed'))->toBe([])
        ->and($names('?search=NIMI'))->toBe(['oma-nimi.com'])
        ->and($names('?search=%25'))->toBe([])
        ->and($names('?expires_before='.now()->toDateString()))->toBe(['vanha.com']);
});

it('sends new nameservers to the registry, and says how it is getting on', function () {
    Queue::fake();
    ($this->elsewhere)();
    $new = ['nameservers' => [['host' => 'NS1.Uusi.net'], ['host' => 'ns.oma-nimi.com', 'addresses' => ['8.8.8.8', '2001:4860:4860::8888']]]];

    $change = callApi('PUT', '/domains/oma-nimi.com/nameservers', $new)->assertAccepted()->json('data');
    expect($change)->toMatchArray(['domain' => 'oma-nimi.com', 'kind' => 'nameservers', 'status' => 'in_progress', 'finished_at' => null, 'goes_ahead_at' => null])
        ->and(callApi('GET', '/domains/oma-nimi.com')->json('data.changes_under_way.*.id'))->toBe([$change['id']])
        // While that is on its way there can't be another.
        ->and(callApi('PUT', '/domains/oma-nimi.com/nameservers', $new)->assertConflict()->json('error.code'))->toBe('change_pending');

    $operation = clientAreaOperation(RegistryOperationType::SetNameservers);
    expect($operation->uuid)->toBe($change['id'])
        ->and($operation->request['nameservers'])->toBe([['hostname' => 'ns1.uusi.net', 'addresses' => []], ['hostname' => 'ns.oma-nimi.com', 'addresses' => ['8.8.8.8', '2001:4860:4860::8888']]]);

    foreach ([
        [RegistryOperationStatus::Waiting, 'by_hand'], [RegistryOperationStatus::NeedsHuman, 'by_hand'], [RegistryOperationStatus::Retrying, 'in_progress'],
        [RegistryOperationStatus::Failed, 'failed'], [RegistryOperationStatus::Cancelled, 'cancelled'], [RegistryOperationStatus::Succeeded, 'done'],
    ] as [$status, $said]) {
        $operation->update(['status' => $status, 'error_message' => 'The registry said something for staff only.']);
        $answer = callApi('GET', "/domains/oma-nimi.com/changes/{$change['id']}");
        expect($answer->json('data.status'))->toBe($said)
            ->and($answer->getContent())->not->toContain('for staff only');
    }
});

it('makes the change at once where the registry is quick, and says so when there was nothing to change', function () {
    ($this->elsewhere)();
    $new = ['nameservers' => [['host' => 'ns1.uusi.net'], ['host' => 'ns2.uusi.net']]];

    callApi('PUT', '/domains/oma-nimi.com/nameservers', $new)->assertAccepted();
    expect(callApi('GET', '/domains/oma-nimi.com')->json('data.nameservers.*.host'))->toBe(['ns1.uusi.net', 'ns2.uusi.net']);

    expect(callApi('PUT', '/domains/oma-nimi.com/nameservers', $new)->assertOk()->json('data'))->toMatchArray(['id' => null, 'kind' => 'nameservers', 'status' => 'unchanged'])
        ->and(callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => true])->assertOk()->json('data.status'))->toBe('unchanged')
        ->and(callApi('PUT', '/domains/oma-nimi.com/auto-renew', ['auto_renew' => true])->assertOk()->json('data.status'))->toBe('unchanged')
        ->and(callApi('PUT', '/domains/oma-nimi.com/auto-renew', ['auto_renew' => false])->assertOk()->json('data'))->toMatchArray(['kind' => 'auto_renew', 'status' => 'done'])
        ->and(callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => false])->assertAccepted()->json('data'))->toMatchArray(['kind' => 'unlock', 'status' => 'done'])
        ->and(callApi('GET', '/domains/oma-nimi.com/changes')->json('data.*.kind'))->toBe(['unlock', 'nameservers']);
});

it('leaves the checks we run by ourselves out of a domain’s changes', function () {
    RegistryOperation::factory()->create(['domain_id' => $this->domain->id, 'type' => RegistryOperationType::Sync]);
    $own = RegistryOperation::query()->sole();

    expect(callApi('GET', '/domains/oma-nimi.com/changes')->json('data'))->toBe([]);
    callApi('GET', "/domains/oma-nimi.com/changes/{$own->uuid}")->assertNotFound();
    callApi('GET', '/domains/oma-nimi.com/changes/jotain')->assertNotFound();
});

it('adds and removes DS records, where they aren’t ours to look after', function () {
    $ds = ['key_tag' => 2371, 'algorithm' => 13, 'digest_type' => 2, 'digest' => strtoupper(str_repeat('ab', 32))];
    expect(callApi('POST', '/domains/oma-nimi.com/ds-records', $ds)->assertConflict()->json('error.code'))->toBe('dnssec_managed_by_zone');

    ($this->elsewhere)();
    callApi('POST', '/domains/oma-nimi.com/ds-records', $ds)->assertAccepted();
    $kept = callApi('GET', '/domains/oma-nimi.com')->json('data.ds_records.0');
    expect($kept)->toMatchArray(['key_tag' => 2371, 'digest' => str_repeat('ab', 32)])
        ->and(callApi('POST', '/domains/oma-nimi.com/ds-records', $ds)->assertOk()->json('data.status'))->toBe('unchanged')
        ->and(callApi('POST', '/domains/oma-nimi.com/ds-records', ['key_tag' => 1] + $ds)->assertConflict()->json('error.code'))->toBe('too_many_ds_records')
        ->and(callApi('POST', '/domains/oma-nimi.com/ds-records', ['digest_type' => 4] + $ds)->assertUnprocessable()->json('error.fields.digest'))->toBe(['A digest of this type is 96 hexadecimal characters long.']);

    callApi('DELETE', '/domains/oma-nimi.com/ds-records/999999')->assertNotFound();
    callApi('DELETE', "/domains/oma-nimi.com/ds-records/{$kept['id']}")->assertAccepted();
    expect(callApi('GET', '/domains/oma-nimi.com')->json('data.ds_records'))->toBe([]);

    $this->domain->tld->update(['supports_dnssec' => false]);
    expect(callApi('POST', '/domains/oma-nimi.com/ds-records', $ds)->json('error.code'))->toBe('dnssec_not_supported');
});

it('refuses what the client area refuses, each with its own code', function (Closure $arrange, array $call, string $code) {
    $arrange();

    expect(callApi(...$call)->json('error.code'))->toBe($code);
})->with([
    'not active' => [fn () => test()->domain->update(['status' => DomainStatus::Expired]), ['PUT', '/domains/oma-nimi.com/lock', ['locked' => false]], 'domain_not_active'],
    'suspended' => [fn () => test()->domain->update(['suspended_at' => now()]), ['PUT', '/domains/oma-nimi.com/lock', ['locked' => false]], 'domain_suspended'],
    'frozen, unlocking' => [fn () => test()->account->update(['frozen_at' => now()]), ['PUT', '/domains/oma-nimi.com/lock', ['locked' => false]], 'account_frozen'],
    'frozen, a key' => [fn () => test()->account->update(['frozen_at' => now()]), ['POST', '/domains/oma-nimi.com/transfer-key'], 'account_frozen'],
    'frozen, reading one' => [fn () => test()->account->update(['frozen_at' => now()]), ['GET', '/domains/oma-nimi.com/transfer-key'], 'account_frozen'],
    'DNSSEC on here' => [fn () => test()->zone->update(['dnssec_state' => 'on']), ['PUT', '/domains/oma-nimi.com/nameservers', ['nameservers' => [['host' => 'ns1.uusi.net'], ['host' => 'ns2.uusi.net']]]], 'dnssec_in_use'],
    'no key yet' => [fn () => null, ['GET', '/domains/oma-nimi.com/transfer-key'], 'transfer_key_not_ready'],
    'no privacy' => [fn () => null, ['PUT', '/domains/oma-nimi.com/privacy', ['hidden' => true]], 'privacy_not_supported'],
]);

it('has no lock to open on a .fi domain', function () {
    $fi = Tld::query()->where('name', 'fi')->sole();
    Domain::factory()->for($this->account)->for($fi)->create(['name' => 'oma.fi', 'unicode_name' => 'oma.fi']);

    expect(callApi('PUT', '/domains/oma.fi/lock', ['locked' => false])->assertConflict()->json('error.code'))->toBe('lock_not_supported');
});

it('hides the holder for anybody who looks after domains, and shows them only for an owner with the holder’s yes', function () {
    $this->domain->tld->update(['supports_privacy' => true]);
    $this->registry->hides('oma-nimi.com', false);
    callApi('PUT', '/domains/oma-nimi.com/privacy', ['hidden' => true])->assertAccepted();
    expect(callApi('GET', '/domains/oma-nimi.com')->json('data.holder_hidden'))->toBeTrue();

    expect(callApi('PUT', '/domains/oma-nimi.com/privacy', ['hidden' => false])->assertUnprocessable()->json('error.code'))->toBe('holder_consent_required');

    $technical = User::factory()->create();
    $this->account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $yes = ['hidden' => false, 'holder_agrees' => true];
    callApi('PUT', '/domains/oma-nimi.com/privacy', $yes, token: apiToken($technical, $this->account))->assertForbidden();

    callApi('PUT', '/domains/oma-nimi.com/privacy', $yes)->assertAccepted();
    expect($this->registry->isHidden('oma-nimi.com'))->toBeFalse()
        ->and(AuditLog::query()->where('event', 'domain.privacy_requested')->latest('id')->first()->context)->toMatchArray(['hidden' => false, 'holder_agrees' => true]);
});

it('gives a transfer key only to a token made for it, and tells the owners each time', function () {
    $everythingElse = array_values(array_filter(ApiScope::cases(), fn (ApiScope $scope): bool => $scope !== ApiScope::TransferKey));
    callApi('POST', '/domains/oma-nimi.com/transfer-key', token: apiToken($this->user, $this->account, $everythingElse))->assertForbidden();

    callApi('POST', '/domains/oma-nimi.com/transfer-key')->assertAccepted()->assertJsonPath('data.kind', 'transfer_key');
    Notification::assertSentTimes(SecurityAlert::class, 2);
    $key = callApi('GET', '/domains/oma-nimi.com/transfer-key')->assertOk();

    expect($key->json('data'))->toBe(['domain' => 'oma-nimi.com', 'transfer_key' => 'SALAINEN-KOODI-123'])
        ->and($key->headers->get('Cache-Control'))->toContain('no-store')
        ->and(AuditLog::query()->where('event', 'domain.auth_code_shown')->sole()->context)->toBe(['domain' => 'oma-nimi.com', 'api_token' => 'Testiohjelma']);
    Notification::assertSentTo($this->user, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TRANSFER_CODE_SHOWN && $alert->details['token'] === 'Testiohjelma');

    // Every time, and only a few times a minute.
    callApi('GET', '/domains/oma-nimi.com/transfer-key')->assertOk();
    expect(AuditLog::query()->where('event', 'domain.auth_code_shown')->count())->toBe(2);
    config()->set('northname.api.budgets.transfer_keys', 2);
    callApi('GET', '/domains/oma-nimi.com/transfer-key')->assertStatus(429);
});

it('waits for the owners where the account has it so', function () {
    $this->account->update(['change_delay' => true]);
    ($this->elsewhere)();
    $new = ['nameservers' => [['host' => 'ns1.uusi.net'], ['host' => 'ns2.uusi.net']]];
    $held = callApi('PUT', '/domains/oma-nimi.com/nameservers', $new)->assertAccepted()->json('data');
    $change = DelayedChange::query()->sole();

    expect($held)->toMatchArray(['id' => $change->uuid, 'kind' => 'nameservers', 'status' => 'waiting_for_owners', 'finished_at' => null])
        ->and($held['goes_ahead_at'])->toBe($change->effective_at->utc()->format('Y-m-d\TH:i:s\Z'))
        ->and(callApi('GET', '/domains/oma-nimi.com')->json('data.changes_under_way.*.status'))->toBe(['waiting_for_owners'])
        ->and(callApi('PUT', '/domains/oma-nimi.com/nameservers', $new)->assertConflict()->json('error.code'))->toBe('change_pending')
        ->and(callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => false])->json('data'))->toMatchArray(['kind' => 'unlock', 'status' => 'waiting_for_owners'])
        ->and(callApi('POST', '/domains/oma-nimi.com/transfer-key')->json('data.status'))->toBe('waiting_for_owners')
        // Not even a token gets round it.
        ->and(callApi('GET', '/domains/oma-nimi.com/transfer-key')->json('error.code'))->toBe('transfer_key_not_ready');

    app(ChangeDelay::class)->confirm($change, $this->user);
    expect(callApi('GET', "/domains/oma-nimi.com/changes/{$change->uuid}")->json('data.status'))->toBe('released')
        ->and(callApi('GET', '/domains/oma-nimi.com')->json('data.nameservers.0.host'))->toBe('ns1.uusi.net');

    $change->update(['status' => DelayedChangeStatus::Cancelled]);
    expect(callApi('GET', "/domains/oma-nimi.com/changes/{$change->uuid}")->json('data.status'))->toBe('cancelled');
});

it('says when a registry refused a change', function () {
    $this->registry->failNext('setLock', RegistryError::permanent('refused', 'No.'));
    $id = callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => false])->json('data.id');

    expect(callApi('GET', "/domains/oma-nimi.com/changes/{$id}")->json('data'))->toMatchArray(['kind' => 'unlock', 'status' => 'failed'])
        ->and(callApi('GET', '/domains/oma-nimi.com')->json('data.locked'))->toBeTrue();
});

it('adds a contact, checked against the registries it is for', function () {
    $person = [
        'type' => 'person', 'first_name' => 'Liisa', 'last_name' => 'Uusi', 'email' => 'liisa@example.org', 'phone' => '040 123 4567',
        'address_line1' => 'Katu 1', 'postal_code' => '00100', 'city' => 'Helsinki', 'country_code' => 'fi',
    ];

    $made = callApi('POST', '/contacts', $person)->assertCreated()->json('data');
    expect($made)->toMatchArray(['type' => 'person', 'phone' => '+358401234567', 'country_code' => 'FI', 'identity_on_file' => false, 'default' => false])
        ->and(callApi('GET', '/contacts')->json('data.*.id'))->toBe([$this->holder->id, $made['id']])
        ->and(callApi('POST', '/contacts', ['endings' => ['fi']] + $person)->assertUnprocessable()->json('error.fields'))->toHaveKey('fi_identity')
        ->and(callApi('POST', '/contacts', ['endings' => ['zz']] + $person)->json('error.fields'))->toHaveKey('endings.0')
        ->and(callApi('POST', '/contacts', ['phone' => '12'] + $person)->json('error.fields.phone'))->toBe(['Enter a phone number with its country code, e.g. +358 40 123 4567.'])
        // A code that isn't one is noticed even without naming the ending.
        ->and(callApi('POST', '/contacts', ['fi_identity' => '131052-308X'] + $person)->json('error.fields'))->toHaveKey('fi_identity');

    $withCode = callApi('POST', '/contacts', ['fi_identity' => '131052-308T'] + $person, ['Idempotency-Key' => 'henkilö'])->json('data');
    expect($withCode)->toBeNull();
    $withCode = callApi('POST', '/contacts', ['fi_identity' => '131052-308T'] + $person, ['Idempotency-Key' => 'henkilo'])->assertCreated();
    expect($withCode->getContent())->not->toContain('308T')
        ->and(Contact::query()->findOrFail($withCode->json('data.id'))->registry_data)->toBe(['fi_identity' => '131052-308T']);
});

it('corrects a contact’s address, and tells the registries of its domains', function () {
    $corrected = callApi('PATCH', "/contacts/{$this->holder->id}", ['city' => 'Turku', 'postal_code' => '20100'])->assertOk()->json('data');

    expect($corrected)->toMatchArray(['city' => 'Turku', 'postal_code' => '20100', 'phone' => '+358401234567'])
        ->and(clientAreaOperation(RegistryOperationType::SetContacts)->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and(callApi('PATCH', "/contacts/{$this->holder->id}", ['postal_code' => '1'])->assertUnprocessable()->json('error.fields.postal_code'))->toBe(['A Finnish postcode has five digits.'])
        ->and(callApi('PATCH', "/contacts/{$this->holder->id}", ['organization' => 'Toinen Oy'])->json('error.fields.organization'))->toBe(['There is no such field here.']);

    // One without domains is only ours to correct.
    $unused = Contact::factory()->for($this->account)->create(['phone' => '+358401234567', 'postal_code' => '00100', 'country_code' => 'FI', 'address_line2' => 'Ovi 2']);
    $before = RegistryOperation::query()->count();
    expect(callApi('PATCH', "/contacts/{$unused->id}", ['city' => 'Oulu', 'address_line2' => null])->assertOk()->json('data'))->toMatchArray(['city' => 'Oulu', 'address_line2' => null])
        ->and(callApi('PATCH', "/contacts/{$unused->id}", ['postal_code' => '1'])->assertUnprocessable()->json('error.fields'))->toHaveKey('postal_code')
        ->and(RegistryOperation::query()->count())->toBe($before);
});
