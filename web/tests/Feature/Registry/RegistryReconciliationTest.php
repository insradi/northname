<?php

use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Enums\DriftStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryCheckStatus;
use App\Filament\Resources\RegistryDrifts\Pages\ListRegistryDrifts;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Registry\BackendManager;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegistrySnapshot;
use App\Registry\Fake\FakeBackend;
use App\Registry\Reconciliation\DriftDetector;
use App\Registry\Reconciliation\RegistryDrifts;
use App\Registry\RegistryError;
use App\Security\SecurityAlerts;
use App\Settings\MissingSettingException;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P43: what the registries say against Northname's records. Drift is made at the fake registry behind Northname's
 * back, found by `registry:reconcile`, and fixed through the admin actions. Only .com domains are used: .com is a
 * Dynadot ending, which lists its whole account, and the one fake registry answers for it.
 */

beforeEach(function () {
    Notification::fake();
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    config(['northname.reconciliation.list_accounts' => ['dynadot']]);
});

/**
 * A customer's .com domain that the registry holds exactly as Northname records it.
 *
 * @return array{0: User, 1: Domain}
 */
function reconciledDomain(FakeBackend $registry, string $name): array
{
    [$user, , $domain] = clientAreaDomain($registry, $name);
    // Northname's domains are locked (the factory's default); the fake registry starts them unlocked.
    $registry->setLock($name, true);

    return [$user, $domain];
}

function openDriftFor(string $name, DriftField $field): RegistryDrift
{
    return RegistryDrift::query()
        ->where('domain_name', $name)
        ->where('field', $field->value)
        ->where('status', DriftStatus::Open->value)
        ->sole();
}

function asRegistryStaff(User $staff): void
{
    test()->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
}

it('finds drift seeded at the registry and fixes it through the admin actions', function () {
    reconciledDomain($this->registry, 'samaa.com');
    [, $moved] = reconciledDomain($this->registry, 'vanhentuu.com');
    [$hijackedOwner, $hijacked] = reconciledDomain($this->registry, 'nimipalvelin.com');
    [, $signed] = reconciledDomain($this->registry, 'allekirjoitettu.com');
    [, $unlocked] = reconciledDomain($this->registry, 'lukko.com');
    [$goneOwner, $gone] = reconciledDomain($this->registry, 'poissa.com');
    [, $renewed] = reconciledDomain($this->registry, 'uusittu.com');
    reconciledDomain($this->registry, 'itsestaan.com');
    [, $buried] = reconciledDomain($this->registry, 'haudattu.com');

    foreach (['ns1.northname.example', 'ns2.northname.example'] as $index => $host) {
        $hijacked->nameservers()->create(['hostname' => $host, 'position' => $index + 1]);
    }

    $this->registry->setNameservers('nimipalvelin.com', [new Nameserver('ns1.northname.example'), new Nameserver('ns2.northname.example')]);

    $lapsed = now()->subDays(5)->startOfSecond()->toImmutable();
    $renewed->update(['status' => DomainStatus::Expired, 'expires_at' => $lapsed]);
    $this->registry->moveExpiry('uusittu.com', $lapsed);
    $buried->update(['status' => DomainStatus::Deleted]);
    $ds = new DsData(12345, 13, 2, str_repeat('ab', 32));

    // A night with nothing changed: nothing to report.
    $this->artisan('registry:reconcile')->expectsOutputToContain('Dynadot (8 domains)')->assertSuccessful();

    expect(RegistryDrift::query()->where('status', DriftStatus::Open->value)->pluck('domain_name')->all())->toBe(['haudattu.com']);

    // Then, behind Northname's back:
    $this->registry->moveExpiry('vanhentuu.com', CarbonImmutable::parse('2031-05-04 10:00:00'));
    $this->registry->setNameservers('nimipalvelin.com', [new Nameserver('ns1.evil.example'), new Nameserver('ns2.evil.example')]);
    $this->registry->addDs('allekirjoitettu.com', $ds);
    $this->registry->setLock('lukko.com', false);
    $this->registry->drop('poissa.com');
    $this->registry->withDomain('tuntematon.com');
    // Renewed at the registry some other way, while it lapsed here.
    $this->registry->moveExpiry('uusittu.com', $lapsed->addYear());
    $this->registry->renewsByItself('itsestaan.com');

    $this->artisan('registry:reconcile')->assertSuccessful();

    $check = RegistryCheck::query()->latest('id')->firstOrFail();

    expect($check->backend)->toBe(RegistryBackend::Dynadot)
        ->and($check->status)->toBe(RegistryCheckStatus::Done)
        ->and($check->checked)->toBe(8)
        ->and($check->unreadable)->toBe(0)
        ->and($check->differences)->toBe(9)
        ->and(RegistryDrift::query()->where('domain_name', 'samaa.com')->exists())->toBeFalse()
        ->and(openDriftFor('vanhentuu.com', DriftField::Expiry)->getAttribute('theirs'))->toBe('2031-05-04')
        ->and(DriftDetector::hostnames(openDriftFor('nimipalvelin.com', DriftField::Nameservers)->getAttribute('theirs')))->toBe(['ns1.evil.example', 'ns2.evil.example'])
        ->and(openDriftFor('allekirjoitettu.com', DriftField::Ds)->getAttribute('theirs'))->toBe([$ds->toArray()])
        ->and(openDriftFor('lukko.com', DriftField::Lock)->getAttribute('theirs'))->toBeFalse()
        ->and(openDriftFor('poissa.com', DriftField::Missing)->getAttribute('domain_id'))->toBe($gone->id)
        ->and(openDriftFor('tuntematon.com', DriftField::Unknown)->getAttribute('domain_id'))->toBeNull()
        ->and(openDriftFor('uusittu.com', DriftField::Expiry)->getAttribute('theirs'))->toBe($lapsed->addYear()->toDateString())
        ->and(openDriftFor('uusittu.com', DriftField::Status)->getAttribute('theirs'))->toBe(DomainStatus::Active->value)
        ->and(openDriftFor('itsestaan.com', DriftField::AutoRenew)->getAttribute('theirs'))->toBeTrue()
        ->and(openDriftFor('haudattu.com', DriftField::Status)->getAttribute('ours'))->toBe(DomainStatus::Deleted->value)
        // Nothing is changed unseen.
        ->and($moved->fresh()?->expires_at?->toDateString())->toBe($moved->expires_at?->toDateString())
        ->and($gone->fresh()?->status)->toBe(DomainStatus::Active);

    // Other nameservers at the registry is what a hijack looks like: the owners hear at once, and staff are told.
    Notification::assertSentTo($hijackedOwner, SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::NAMESERVERS_CHANGED
        && $alert->domain === 'nimipalvelin.com'
        && $alert->details['after'] === ['ns1.evil.example', 'ns2.evil.example']);
    Notification::assertSentTo($this->staff, DatabaseNotification::class);

    asRegistryStaff($this->staff);
    $this->get('/admin/registry-drift')->assertOk()->assertSee('nimipalvelin.com')->assertSee('ns1.evil.example');

    // A missing domain needs to be told what happened, and a dismissal needs a reason.
    Livewire::test(ListRegistryDrifts::class)
        ->callTableAction('acceptDrift', openDriftFor('poissa.com', DriftField::Missing), ['outcome' => null])
        ->assertHasTableActionErrors(['outcome' => 'required']);

    Livewire::test(ListRegistryDrifts::class)
        ->callTableAction('dismissDrift', openDriftFor('itsestaan.com', DriftField::AutoRenew), ['note' => ''])
        ->assertHasTableActionErrors(['note' => 'required']);

    Livewire::test(ListRegistryDrifts::class)
        // A name Northname doesn't know can't be imported, and the registry's own renewal is switched off there.
        ->assertTableActionHidden('acceptDrift', openDriftFor('tuntematon.com', DriftField::Unknown))
        ->assertTableActionHidden('acceptDrift', openDriftFor('itsestaan.com', DriftField::AutoRenew))
        ->callTableAction('acceptDrift', openDriftFor('vanhentuu.com', DriftField::Expiry))
        ->callTableAction('acceptDrift', openDriftFor('nimipalvelin.com', DriftField::Nameservers))
        ->callTableAction('acceptDrift', openDriftFor('allekirjoitettu.com', DriftField::Ds))
        ->callTableAction('acceptDrift', openDriftFor('lukko.com', DriftField::Lock))
        ->callTableAction('acceptDrift', openDriftFor('poissa.com', DriftField::Missing), ['outcome' => RegistryDrifts::MOVED_AWAY])
        // The new status brings the new expiry date with it: they are one renewal at the registry.
        ->callTableAction('acceptDrift', openDriftFor('uusittu.com', DriftField::Status))
        ->callTableAction('acceptDrift', openDriftFor('haudattu.com', DriftField::Status))
        ->callTableAction('dismissDrift', openDriftFor('itsestaan.com', DriftField::AutoRenew), ['note' => 'Renew option switched off at Dynadot'])
        ->callTableAction('dismissDrift', openDriftFor('tuntematon.com', DriftField::Unknown), ['note' => 'The owner’s own domain']);

    expect(RegistryDrift::query()->where('status', DriftStatus::Open->value)->count())->toBe(0)
        ->and($moved->fresh()?->expires_at?->toDateString())->toBe('2031-05-04')
        // Only the date changes; the time of day Northname had stays.
        ->and($moved->fresh()?->expires_at?->format('H:i:s'))->toBe($moved->expires_at?->format('H:i:s'))
        ->and($hijacked->nameservers()->orderBy('position')->pluck('hostname')->all())->toBe(['ns1.evil.example', 'ns2.evil.example'])
        ->and($signed->dsRecords()->sole()->key_tag)->toBe(12345)
        ->and($unlocked->fresh()?->transfer_lock)->toBeFalse()
        ->and($gone->fresh()?->status)->toBe(DomainStatus::TransferredOut)
        ->and($renewed->fresh()?->status)->toBe(DomainStatus::Active)
        ->and($renewed->fresh()?->expires_at?->toDateString())->toBe($lapsed->addYear()->toDateString())
        ->and($buried->fresh()?->status)->toBe(DomainStatus::Active)
        ->and(RegistryDrift::query()->where('domain_name', 'uusittu.com')->where('status', DriftStatus::Accepted->value)->count())->toBe(2)
        ->and(AuditLog::query()->where('event', 'registry_drift.accepted')->count())->toBe(8)
        ->and(AuditLog::query()->where('event', 'registry_drift.dismissed')->count())->toBe(2)
        ->and(AuditLog::query()->where('event', 'registry_drift.accepted')->where('user_id', $this->staff->id)->count())->toBe(8);

    // Recorded as moved away, which the owners hear about like any transfer away (P49).
    Notification::assertSentTo($goneOwner, SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TRANSFERRED_AWAY);

    // The next night finds nothing new: accepted ones now agree, and dismissed ones stay dismissed while unchanged.
    $this->artisan('registry:reconcile')->assertSuccessful();

    expect(RegistryDrift::query()->where('status', DriftStatus::Open->value)->count())->toBe(0)
        ->and(RegistryCheck::query()->latest('id')->firstOrFail()->differences)->toBe(0);

    // Switched off at the registry, and later on again: that is raised again.
    $this->registry->renewsByItself('itsestaan.com', false);
    $this->artisan('registry:reconcile')->assertSuccessful();
    $this->registry->renewsByItself('itsestaan.com');
    $this->artisan('registry:reconcile')->assertSuccessful();

    expect(openDriftFor('itsestaan.com', DriftField::AutoRenew)->getAttribute('theirs'))->toBeTrue()
        ->and(RegistryDrift::query()->where('domain_name', 'itsestaan.com')->where('status', DriftStatus::Resolved->value)->value('note'))->toBe('Renew option switched off at Dynadot');
});

it('resolves a difference by itself once the two agree again', function () {
    reconciledDomain($this->registry, 'oma.com');
    $this->registry->setLock('oma.com', false);

    $this->artisan('registry:reconcile')->assertSuccessful();

    expect(openDriftFor('oma.com', DriftField::Lock)->getAttribute('ours'))->toBeTrue();

    $this->registry->setLock('oma.com', true);
    $this->artisan('registry:reconcile')->assertSuccessful();

    expect(RegistryDrift::query()->sole()->status)->toBe(DriftStatus::Resolved)
        ->and(RegistryDrift::query()->sole()->getAttribute('closed_at'))->not->toBeNull();
});

it('counts a domain the registry could not answer for as unreadable, never as missing', function () {
    $this->registry->withoutAccountListing();
    reconciledDomain($this->registry, 'hidas.com');
    $this->registry->failNext('info', RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'The registry did not answer.'));

    $this->artisan('registry:reconcile')->assertSuccessful();

    $check = RegistryCheck::query()->sole();

    expect($check->status)->toBe(RegistryCheckStatus::Done)
        ->and($check->checked)->toBe(0)
        ->and($check->unreadable)->toBe(1)
        ->and($check->message)->toContain('hidas.com (The registry did not answer.)')
        ->and(RegistryDrift::query()->count())->toBe(0);
});

it('fails the whole run when the registry cannot be asked at all, and changes nothing', function () {
    [, $domain] = reconciledDomain($this->registry, 'oma.com');
    $this->registry->drop('oma.com');
    $this->registry->failNext('snapshot', RegistryError::needsHuman('dynadot_access', 'Dynadot refused the API key.'));

    $this->artisan('registry:reconcile')->assertSuccessful();

    $check = RegistryCheck::query()->sole();

    expect($check->status)->toBe(RegistryCheckStatus::Failed)
        ->and($check->message)->toBe('Dynadot refused the API key.')
        ->and($check->finished_at)->not->toBeNull()
        ->and(RegistryDrift::query()->count())->toBe(0)
        ->and($domain->fresh()?->status)->toBe(DomainStatus::Active);

    Notification::assertSentTo($this->staff, DatabaseNotification::class);
});

it('skips a registry that is not set up yet, without alarming anyone', function (string $says) {
    reconciledDomain($this->registry, 'oma.com');

    if ($says === 'the settings exception') {
        // Dynadot and Traficom say so with the settings' own exception.
        app(BackendManager::class)->fake(new class extends FakeBackend
        {
            public function snapshot(array $domains, float $deadline): RegistrySnapshot
            {
                throw MissingSettingException::for('Registries', 'Dynadot API key');
            }
        });
    } else {
        // OVH turns it into a registry error that names the setting.
        $this->registry->failNext('snapshot', RegistryError::needsHuman(RegistryError::MISSING_SETTING, 'OVH application key is not set. Enter it in Admin → Settings → Registries.'));
    }

    $this->artisan('registry:reconcile')->assertSuccessful();

    $check = RegistryCheck::query()->sole();

    expect($check->status)->toBe(RegistryCheckStatus::Skipped)
        ->and($check->message)->toContain('Admin → Settings → Registries')
        ->and(RegistryDrift::query()->count())->toBe(0);

    Notification::assertNothingSentTo($this->staff);
})->with(['the settings exception', 'a registry error']);

it('carries on in the next job when the time runs out, and ends the run once', function () {
    config(['northname.reconciliation.budget_seconds' => 0]);
    $this->registry->withoutAccountListing();

    foreach (['eka.com', 'toka.com', 'kolmas.com'] as $name) {
        reconciledDomain($this->registry, $name);
    }

    $this->registry->drop('kolmas.com');

    $this->artisan('registry:reconcile')->assertSuccessful();

    $check = RegistryCheck::query()->sole();

    // Always one domain a job at the least, so a slow registry still gets through them all.
    expect($check->status)->toBe(RegistryCheckStatus::Done)
        ->and($check->checked)->toBe(3)
        ->and($check->differences)->toBe(1)
        ->and($this->registry->callCount('snapshot'))->toBe(3)
        ->and(openDriftFor('kolmas.com', DriftField::Missing)->getAttribute('registry_check_id'))->toBe($check->id);

    Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
});

it('checks one domain from the command line and prints what differs', function () {
    reconciledDomain($this->registry, 'oma.com');
    $this->registry->moveExpiry('oma.com', CarbonImmutable::parse('2030-01-02'));

    $this->artisan('registry:reconcile', ['--domain' => 'oma.com'])
        ->expectsOutputToContain('registry: 2030-01-02')
        ->expectsOutputToContain('oma.com at Dynadot: done, 1 checked, 1 new difference(s)')
        ->assertSuccessful();

    expect(RegistryCheck::query()->sole()->source)->toBe(RegistryCheck::STAFF);

    $this->artisan('registry:reconcile', ['--domain' => 'ei-meidan.com'])->assertFailed();
    $this->artisan('registry:reconcile', ['--backend' => 'nothing'])->assertFailed();
});

it('lets staff ask the registry again, and start every check, from the list', function () {
    reconciledDomain($this->registry, 'oma.com');
    $this->registry->setLock('oma.com', false);
    $this->artisan('registry:reconcile')->assertSuccessful();

    // Put right at the registry in the meantime.
    $this->registry->setLock('oma.com', true);
    asRegistryStaff($this->staff);

    Livewire::test(ListRegistryDrifts::class)
        ->assertSee('Last checks')
        ->callTableAction('checkDriftAgain', openDriftFor('oma.com', DriftField::Lock))
        ->assertNotified();

    expect(RegistryDrift::query()->sole()->status)->toBe(DriftStatus::Resolved)
        ->and(RegistryCheck::query()->latest('id')->firstOrFail()->source)->toBe(RegistryCheck::STAFF);

    Livewire::test(ListRegistryDrifts::class)->callAction('checkRegistriesNow')->assertNotified();

    expect(RegistryCheck::query()->count())->toBe(3)
        ->and(RegistryCheck::query()->latest('id')->firstOrFail()->status)->toBe(RegistryCheckStatus::Done);
});

it('keeps the drift list to staff', function () {
    $this->actingAs(User::factory()->create())->get('/admin/registry-drift')->assertForbidden();
});
