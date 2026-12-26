<?php

use App\Enums\WatchStage;
use App\Models\Tld;
use App\NameWatch\NameLookup;
use App\NameWatch\Sighting;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;

/*
 * P65: what one look at somebody else's name sees, from the registry's public record and from our own connection to it.
 * "Now" is 10 March 2027, noon.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->rdap = watchedWorld();
    $this->registry = app(BackendManager::class)->fake();
});

/**
 * One look at one name.
 */
function lookAt(string $name, bool $due = false): Sighting|string
{
    $tld = Tld::query()->where('name', explode('.', $name, 2)[1])->sole();

    return app(NameLookup::class)->look($tld, [$name => $due])[$name];
}

it('reads the stage and the dates of a name from its public record, and asks nobody else', function (string $name, array $statuses, ?string $expires, WatchStage $stage, ?string $day, ?string $freeFrom) {
    $this->rdap->registered($name, $expires, $statuses);
    $seen = lookAt($name);

    expect($seen)->toBeInstanceOf(Sighting::class)
        ->and($seen->stage)->toBe($stage)
        ->and($seen->expiresAt?->toDateTimeString())->toBe($day)
        ->and($seen->freeFrom?->toDateTimeString())->toBe($freeFrom)
        ->and($seen->sure)->toBeTrue()
        ->and($seen->vague)->toBeFalse()
        ->and($this->registry->callCount('check'))->toBe(0);
})->with([
    'somebody has it' => ['varattu.com', ['client transfer prohibited'], '2027-11-05T10:00:00Z', WatchStage::Taken, '2027-11-05 10:00:00', null],
    'a record without dates' => ['varattu.com', ['active'], null, WatchStage::Taken, null, null],
    'a date that means never' => ['varattu.com', ['active'], '9999-12-31T00:00:00Z', WatchStage::Taken, null, null],
    'given up by its registrar' => ['varattu.com', ['client hold', 'redemption period'], '2027-02-01T10:00:00Z', WatchStage::Redemption, null, null],
    'given up, the way some registries say it' => ['varattu.com', ['pendingDelete', 'redemptionPeriod'], '2027-02-01T10:00:00Z', WatchStage::Redemption, null, null],
    'being deleted' => ['varattu.com', ['client transfer prohibited', 'pending delete'], '2027-01-10T10:00:00Z', WatchStage::Deleting, null, null],
    'held back by the registry' => ['varattu.com', ['reserved'], null, WatchStage::Withheld, null, null],
    'a .fi name knows when it would become free' => ['varattu.fi', ['active'], '2029-08-15T15:02:40+03:00', WatchStage::Taken, '2029-08-15 12:02:40', '2029-09-15 12:02:40'],
    'a .fi name in its last month' => ['varattu.fi', ['active'], '2027-02-20T15:02:40+02:00', WatchStage::Expired, '2027-02-20 13:02:40', '2027-03-20 13:02:40'],
    'a .fi name in its last month, whatever the record calls it' => ['varattu.fi', ['redemption period'], '2027-02-20T15:02:40+02:00', WatchStage::Expired, '2027-02-20 13:02:40', '2027-03-20 13:02:40'],
    'the month goes by the clock on a Finnish wall' => ['varattu.fi', ['active'], '2027-03-05T12:00:00+02:00', WatchStage::Expired, '2027-03-05 10:00:00', '2027-04-05 09:00:00'],
]);

it('asks the registrar whether a name its registry has renewed by itself is really renewed', function (string $registrar, ?string $says, WatchStage $stage, bool $vague, ?string $day) {
    // The registry has added a year on 10 February, as it does with every name.
    $this->rdap->registered('varattu.com', '2028-02-10T09:00:00Z', registrar: $registrar);

    if ($says !== null) {
        $this->rdap->registrarSays($registrar, 'varattu.com', $says === '' ? null : $says);
    }

    $seen = lookAt('varattu.com');

    expect($seen->stage)->toBe($stage)
        ->and($seen->vague)->toBe($vague)
        ->and($seen->expiresAt?->toDateString())->toBe($day)
        ->and($this->rdap->questions('inside.registrar.test'))->toBe(0);
})->with([
    'its holder hasn’t paid' => ['rdap.registrar.test', '2027-02-10T09:00:00Z', WatchStage::Expired, false, '2027-02-10'],
    'its holder has' => ['rdap.registrar.test', '2028-02-10T09:00:00Z', WatchStage::Taken, false, '2028-02-10'],
    'the registrar’s own record is years old' => ['rdap.registrar.test', '2024-02-10T09:00:00Z', WatchStage::Taken, true, '2028-02-10'],
    'the registrar says nothing of it' => ['rdap.registrar.test', '', WatchStage::Taken, true, '2028-02-10'],
    'the registrar doesn’t know the name' => ['rdap.registrar.test', null, WatchStage::Taken, true, '2028-02-10'],
    'its server would lead into our own network' => ['inside.registrar.test', '2027-02-10T09:00:00Z', WatchStage::Taken, true, '2028-02-10'],
]);

it('doesn’t bother the registrar when nothing has been renewed lately', function (string $since, string $expires) {
    $this->rdap->registered('varattu.com', $expires, registrar: 'rdap.registrar.test', since: $since);

    expect(lookAt('varattu.com')->stage)->toBe(WatchStage::Taken)
        ->and($this->rdap->questions('rdap.registrar.test'))->toBe(0);
})->with([
    'half a year to go' => ['2019-05-01T08:00:00Z', '2027-09-10T09:00:00Z'],
    'renewed long ago' => ['2019-05-01T08:00:00Z', '2028-01-05T09:00:00Z'],
    'registered last month for its first year' => ['2027-02-10T09:00:00Z', '2028-02-10T09:00:00Z'],
]);

it('calls a name free only when our own connection to the registry says so', function () {
    // The public record has nobody, and the registry gives it out: both sides agree.
    $free = lookAt('vapaa.com');

    // The registry doesn't give it out, whatever the reason.
    $this->registry->taken('pidatetty.com');
    $held = lookAt('pidatetty.com');

    // The registry says nothing at all.
    $this->registry->failNext('check', RegistryError::retryable('dynadot_down', 'Dynadot did not answer the search request.'));
    $silence = lookAt('hiljaa.com');

    expect($free->stage)->toBe(WatchStage::Free)
        ->and($free->sure)->toBeTrue()
        ->and($held->stage)->toBe(WatchStage::Withheld)
        ->and($silence)->toBe('Dynadot did not answer the search request.');
});

it('believes our own connection at once when a name’s time has come, though the public record lags behind', function () {
    $this->rdap->registered('varattu.fi', '2027-02-10T12:00:00+02:00');

    $seen = lookAt('varattu.fi', due: true);

    expect($seen->stage)->toBe(WatchStage::Free)->and($seen->sure)->toBeTrue();

    // Not free after all: then the public record says how things stand.
    $this->registry->taken('varattu.fi');

    expect(lookAt('varattu.fi', due: true)->stage)->toBe(WatchStage::Expired);
});

it('has only our own connection to go by where there is no public record we may ask', function (string $ending, string $host) {
    Tld::factory()->create(['name' => $ending]);
    $name = "varattu.{$ending}";
    $this->registry->taken($name);
    $taken = lookAt($name);
    $this->registry->released($name);
    $free = lookAt($name);

    expect($taken->stage)->toBe(WatchStage::Taken)
        ->and($taken->vague)->toBeTrue()
        ->and($free->stage)->toBe(WatchStage::Free)
        // One source alone is asked again before anybody believes it.
        ->and($free->sure)->toBeFalse()
        ->and($this->rdap->questions($host))->toBe(0)
        ->and($this->rdap->asked)->toBe([]);
})->with([
    'an ending without one' => ['io', 'rdap.nic.io'],
    'a server that only speaks plain http' => ['org', 'rdap.org-registry.test'],
    'a server whose terms don’t allow it' => ['xyz', 'rdap.centralnic.com'],
    'names below an ending, which IANA’s list says nothing about' => ['co.fi', 'rdap.fi'],
]);

it('leaves the public record alone while a registry connection is in its sandbox', function (string $setting, string $name) {
    app(SettingsRepository::class)->set('registries', $setting, true, null);
    $this->rdap->registered($name, '2027-11-05T10:00:00Z');
    $this->registry->taken($name);

    expect(lookAt($name)->vague)->toBeTrue()
        ->and($this->rdap->asked)->toBe([]);
})->with([['dynadot_sandbox', 'varattu.com'], ['fi_epp_sandbox', 'varattu.fi']]);

it('leaves a server that turned a question down alone for as long as it asks', function (int $status, array $headers, int $seconds) {
    $this->rdap->refuses('rdap.registry.test', $status, $headers);
    $this->registry->taken('yksi.com', 'kaksi.com', 'kolme.com');

    // Our own connection still says that it isn't free.
    expect(lookAt('yksi.com')->vague)->toBeTrue()
        ->and(lookAt('kaksi.com')->vague)->toBeTrue()
        ->and($this->rdap->questions('rdap.registry.test'))->toBe(1);

    $this->rdap->answersAgain('rdap.registry.test')->registered('kolme.com', '2027-11-05T10:00:00Z');
    $this->travel($seconds - 60)->seconds();
    lookAt('kolme.com');

    expect($this->rdap->questions('rdap.registry.test'))->toBe(1);

    $this->travel(90)->seconds();

    expect(lookAt('kolme.com')->vague)->toBeFalse()
        ->and($this->rdap->questions('rdap.registry.test'))->toBe(2);
})->with([
    'it says for how long' => [429, ['Retry-After' => '600'], 600],
    'it only says no' => [403, [], 3600],
]);

it('reads .ax names from whois, where one "not found" has to be seen twice', function () {
    fakeAxWhois(['varattu.ax' => 'registered-elsewhere', 'kiire.ax' => 'busy']);
    $taken = lookAt('varattu.ax');
    $gone = lookAt('vapaa.ax');

    expect($taken->stage)->toBe(WatchStage::Taken)
        ->and($taken->expiresAt?->toDateString())->toBe('2027-09-08')
        ->and($taken->freeFrom?->toDateString())->toBe('2027-10-09')
        ->and($gone->stage)->toBe(WatchStage::Free)
        ->and($gone->sure)->toBeFalse()
        ->and(lookAt('vapaa.ax', due: true)->sure)->toBeTrue()
        // An answer that isn't one never makes a name look free.
        ->and(lookAt('kiire.ax'))->toBe('whois.ax sent nothing that can be read about kiire.ax.')
        ->and($this->registry->callCount('check'))->toBe(0);

    // Its last day is still its holder's.
    $this->travelTo('2027-09-08 20:00:00');
    expect(lookAt('varattu.ax')->stage)->toBe(WatchStage::Taken);

    $this->travelTo('2027-09-09 01:00:00');
    expect(lookAt('varattu.ax')->stage)->toBe(WatchStage::Expired);
});

it('keeps IANA’s list for a week, and goes on with the old one while the new can’t be read', function () {
    $this->rdap->registered('varattu.com', '2027-11-05T10:00:00Z');
    lookAt('varattu.com');
    $this->travel(8)->days();
    $this->rdap->refuses('data.iana.org', 500);

    expect(lookAt('varattu.com')->vague)->toBeFalse();
});

it('prints what a look at one name sees', function () {
    $this->rdap->registered('varattu.fi', '2027-02-20T15:02:40+02:00');

    $this->artisan('names:look varattu.fi')
        ->expectsOutput('varattu.fi: expired, expires 2027-02-20 13:02:40 UTC, free from 2027-03-20 13:02:40 UTC.')
        ->assertSuccessful();
    $this->artisan('names:look varattu.example')->assertFailed();
});
