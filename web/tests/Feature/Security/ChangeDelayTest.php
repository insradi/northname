<?php

use App\Enums\AccountRole;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Notifications\ChangeDelayed;
use App\Notifications\DelayedChangeClosed;
use App\Registry\BackendManager;
use App\Registry\Fake\FakeBackend;
use App\Security\SecurityLinks;
use Illuminate\Support\Facades\Notification;

// The team page asks for the password first (P51).
beforeEach(fn () => $this->withSession(['auth.password_confirmed_at' => time()]));

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

/**
 * An account with the change delay on and two owners, and its domain.
 *
 * @return array{0: User, 1: User, 2: Account, 3: Domain}
 */
function delayedAccount(FakeBackend $registry): array
{
    [$owner, $account, $domain] = clientAreaDomain($registry, account: ['change_delay' => true]);
    $second = User::factory()->create();
    $account->users()->attach($second->id, ['role' => AccountRole::Owner->value]);

    return [$owner, $second, $account, $domain];
}

it('holds new nameservers for the owners, and makes them once every owner has confirmed', function () {
    [$owner, $second, , $domain] = delayedAccount($this->registry);

    $this->actingAs($owner)
        ->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.uusi.fi\nns2.uusi.fi"])
        ->assertRedirect(route('account.domains.show', $domain))
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'waits 24 hours'));

    $change = DelayedChange::query()->sole();

    expect($change->kind)->toBe(DelayedChangeKind::Nameservers)
        ->and($change->status)->toBe(DelayedChangeStatus::Waiting)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::SetNameservers->value)->exists())->toBeFalse();

    Notification::assertSentTo([$owner, $second], ChangeDelayed::class);

    $this->actingAs($owner)->get(route('account.domains.show', $domain))
        ->assertSee('Waiting for the owners')
        ->assertSee('Change the nameservers of oma-nimi.com to ns1.uusi.fi, ns2.uusi.fi');

    // Each owner confirms from their own email; the change goes ahead with the last one.
    $this->post(SecurityLinks::delayedChange($change, 'confirm', $owner))->assertOk()->assertSee('You have confirmed it.');

    expect($change->fresh()->status)->toBe(DelayedChangeStatus::Waiting);

    $this->post(SecurityLinks::delayedChange($change, 'confirm', $second))->assertOk()->assertSee('The change has been made.');

    expect($change->fresh()->status)->toBe(DelayedChangeStatus::Applied)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::SetNameservers->value)->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->nameservers()->pluck('hostname')->all())->toBe(['ns1.uusi.fi', 'ns2.uusi.fi']);
});

it('lets any owner cancel a waiting change from their email, and then nothing is made', function () {
    [$owner, $second, , $domain] = delayedAccount($this->registry);

    $this->actingAs($owner)->put(route('account.domains.lock', $domain), ['locked' => 0])->assertSessionHasNoErrors();

    $change = DelayedChange::query()->sole();
    $link = (string) Notification::sent($second, ChangeDelayed::class)->sole()->toMail($second)->actionUrl;

    expect($change->kind)->toBe(DelayedChangeKind::Unlock)
        ->and($link)->toContain('/security/changes/'.$change->uuid.'/cancel/'.$second->id);

    $this->get($link)->assertOk()->assertSee('Cancel the change');
    $this->post($link)->assertOk()->assertSee('The change was cancelled, so it will not be made.');

    expect($change->fresh()->status)->toBe(DelayedChangeStatus::Cancelled);
    Notification::assertSentTo($owner, DelayedChangeClosed::class, fn (DelayedChangeClosed $notice): bool => $notice->outcome === DelayedChangeClosed::CANCELLED);

    $this->travel(25)->hours();
    $this->artisan('security:apply-delayed-changes')->assertSuccessful();

    expect(RegistryOperation::query()->where('type', RegistryOperationType::SetLock->value)->exists())->toBeFalse()
        ->and($domain->fresh()->transfer_lock)->toBeTrue();
});

it('makes a waiting change when its time comes, and not before', function () {
    [$owner, , , $domain] = delayedAccount($this->registry);

    $this->actingAs($owner)->post(route('account.domains.transfer-code', $domain))->assertSessionHasNoErrors();

    $this->travel(23)->hours();
    $this->artisan('security:apply-delayed-changes')->assertSuccessful();

    expect(DelayedChange::query()->sole()->status)->toBe(DelayedChangeStatus::Waiting)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::AuthCode->value)->exists())->toBeFalse();

    $this->travel(2)->hours();
    $this->artisan('security:apply-delayed-changes')->assertSuccessful();

    expect(DelayedChange::query()->sole()->status)->toBe(DelayedChangeStatus::Applied)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::AuthCode->value)->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()->auth_code)->toBe('SALAINEN-KOODI-123');
});

it('holds removing someone and taking the owner role from someone, but never leaving', function () {
    [$owner, $second, $account] = delayedAccount($this->registry);
    $technical = User::factory()->create();
    $leaver = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $account->users()->attach($leaver->id, ['role' => AccountRole::Billing->value]);

    $this->actingAs($owner)->delete(route('account.team.destroy', $technical))->assertRedirect(route('account.team'));
    $this->actingAs($owner)->put(route('account.team.update', $second), ['role' => 'billing'])->assertRedirect(route('account.team'));
    $this->actingAs($leaver)->delete(route('account.team.destroy', $leaver))->assertRedirect(route('account'));

    expect($technical->roleIn($account))->toBe(AccountRole::Technical)
        ->and($second->roleIn($account))->toBe(AccountRole::Owner)
        ->and($leaver->roleIn($account))->toBeNull()
        ->and(DelayedChange::query()->orderBy('id')->get()->map(fn (DelayedChange $change): DelayedChangeKind => $change->kind)->all())
        ->toBe([DelayedChangeKind::RemoveMember, DelayedChangeKind::DemoteOwner]);

    $this->travel(25)->hours();
    $this->artisan('security:apply-delayed-changes')->assertSuccessful();

    expect($technical->roleIn($account))->toBeNull()
        ->and($second->roleIn($account))->toBe(AccountRole::Billing);
});

it('turns the change delay on at once, and off only after the wait', function () {
    [$owner, $account] = clientAreaDomain($this->registry);
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->get(route('account.security'))
        ->assertOk()
        ->assertSee('The change delay is off.');

    $this->actingAs($technical)->put(route('account.change-delay'), ['on' => 1])->assertSessionHasErrorsIn('changeDelay', ['on']);
    $this->actingAs($owner)->put(route('account.change-delay'), ['on' => 1])->assertRedirect(route('account.security'));

    expect($account->fresh()->delaysChanges())->toBeTrue();

    $this->actingAs($owner)->put(route('account.change-delay'), ['on' => 0])->assertRedirect(route('account.security'));

    expect($account->fresh()->delaysChanges())->toBeTrue()
        ->and(DelayedChange::query()->sole()->kind)->toBe(DelayedChangeKind::ChangeDelayOff);

    $this->travel(25)->hours();
    $this->artisan('security:apply-delayed-changes')->assertSuccessful();

    expect($account->fresh()->delaysChanges())->toBeFalse();
});

it('lets whoever asked cancel from the client area, but not someone else, and confirming needs an owner', function () {
    [, , $account, $domain] = delayedAccount($this->registry);
    $technical = User::factory()->create();
    $other = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $account->users()->attach($other->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($technical)->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.a.fi\nns2.a.fi"]);
    $change = DelayedChange::query()->sole();

    // Only owners are asked; a second change of the same kind waits its turn.
    Notification::assertNotSentTo($technical, ChangeDelayed::class);
    $this->actingAs($technical)->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.b.fi\nns2.b.fi"])
        ->assertSessionHasErrorsIn('nameservers', ['nameservers']);

    $this->post(SecurityLinks::delayedChange($change, 'confirm', $technical))->assertStatus(422);
    $this->actingAs($other)->post(route('account.changes.cancel', $change))->assertSessionHasErrorsIn('delayedChanges', ['change']);

    expect($change->fresh()->status)->toBe(DelayedChangeStatus::Waiting);

    $this->actingAs($technical)->post(route('account.changes.cancel', $change))->assertSessionHasNoErrors();

    expect($change->fresh()->status)->toBe(DelayedChangeStatus::Cancelled);
});
