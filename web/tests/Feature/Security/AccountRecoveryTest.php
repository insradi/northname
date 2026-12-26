<?php

use App\Enums\AccountRecoveryStatus;
use App\Enums\AccountRole;
use App\Filament\Resources\AccountRecoveries\Pages\ListAccountRecoveries;
use App\Filament\Resources\AccountRecoveries\Pages\ViewAccountRecovery;
use App\Models\AccountRecovery;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountRecoveryCancelled;
use App\Notifications\AccountRecoveryStarted;
use App\Notifications\SecurityAlert;
use App\Registry\BackendManager;
use App\Security\AccountRecoveries;
use App\Security\SecurityAlerts;
use App\Security\SecurityProblem;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    // A customer who lost their second factor, in an account with an owner and a billing member.
    [$this->owner, $this->account] = clientAreaDomain($this->registry);
    $this->customer = customerWithTwoFactor();
    $this->billing = User::factory()->create();
    $this->account->users()->attach($this->customer->id, ['role' => AccountRole::Technical->value]);
    $this->account->users()->attach($this->billing->id, ['role' => AccountRole::Billing->value]);
});

function recoveryStaff(): User
{
    $staff = User::factory()->staff()->withAppAuthentication()->create();
    test()->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $staff;
}

it('starts a recovery only after both identity checks, and tells every email on the accounts', function () {
    recoveryStaff();

    Livewire::test(ListAccountRecoveries::class)
        ->callAction('startRecovery', ['email' => $this->customer->email, 'checks' => ['holder'], 'notes' => ''])
        ->assertNotified();

    expect(AccountRecovery::query()->count())->toBe(0);

    Livewire::test(ListAccountRecoveries::class)
        ->callAction('startRecovery', [
            'email' => strtoupper($this->customer->email),
            'checks' => ['holder', 'orders'],
            'notes' => 'Phoned in; the holder address and the last order matched.',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $recovery = AccountRecovery::query()->sole();

    expect($recovery->status)->toBe(AccountRecoveryStatus::Waiting)
        ->and($recovery->user_id)->toBe($this->customer->id)
        ->and($recovery->identity_checks)->toBe(['holder', 'orders'])
        ->and((int) round(now()->diffInHours($recovery->completes_at)))->toBe(72)
        ->and(AuditLog::query()->where('event', 'security.recovery_opened')->exists())->toBeTrue();

    Notification::assertSentTo([$this->customer, $this->owner, $this->billing], AccountRecoveryStarted::class);
});

it('refuses customers without two-factor authentication, staff, and a second recovery at once', function () {
    $staff = recoveryStaff();
    $recoveries = app(AccountRecoveries::class);
    $checks = array_keys(AccountRecoveries::CHECKS);

    expect(fn () => $recoveries->open($this->owner, $staff, $checks, null))->toThrow(SecurityProblem::class, 'no two-factor authentication')
        ->and(fn () => $recoveries->open($staff, $staff, $checks, null))->toThrow(SecurityProblem::class, 'staff user');

    $recoveries->open($this->customer, $staff, $checks, null);

    expect(fn () => $recoveries->open($this->customer, $staff, $checks, null))->toThrow(SecurityProblem::class, 'already waiting');
});

it('removes two-factor authentication only after the waiting period, and alerts the accounts', function () {
    $staff = recoveryStaff();
    $recovery = app(AccountRecoveries::class)->open($this->customer, $staff, array_keys(AccountRecoveries::CHECKS), null);

    expect(fn () => app(AccountRecoveries::class)->complete($recovery, $staff))->toThrow(SecurityProblem::class, 'waiting period ends');

    Livewire::test(ViewAccountRecovery::class, ['record' => $recovery->getRouteKey()])
        ->assertActionDisabled('completeRecovery');

    expect($this->customer->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

    $this->travel(73)->hours();

    Livewire::test(ViewAccountRecovery::class, ['record' => $recovery->getRouteKey()])
        ->callAction('completeRecovery')
        ->assertNotified();

    $customer = $this->customer->fresh();

    expect($customer->two_factor_secret)->toBeNull()
        ->and($customer->two_factor_recovery_codes)->toBeNull()
        ->and($customer->hasEnabledTwoFactorAuthentication())->toBeFalse()
        ->and($recovery->fresh()->status)->toBe(AccountRecoveryStatus::Completed)
        ->and(AuditLog::query()->where('event', 'security.recovery_completed')->where('user_id', $staff->id)->exists())->toBeTrue();

    Notification::assertSentTo([$this->customer, $this->owner], SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TWO_FACTOR_DISABLED
        && $alert->details['by_staff'] === true);
    Notification::assertNotSentTo($this->billing, SecurityAlert::class);
});

it('lets anyone on the accounts stop it from the email, and staff hear of it', function () {
    $staff = recoveryStaff();
    $recovery = app(AccountRecoveries::class)->open($this->customer, $staff, array_keys(AccountRecoveries::CHECKS), null);
    $link = (string) Notification::sent($this->billing, AccountRecoveryStarted::class)->sole()->toMail($this->billing)->actionUrl;

    expect($link)->toContain('/security/recoveries/'.$recovery->uuid.'/'.$this->billing->id);

    $this->get($link)->assertOk()->assertSee('Cancel the request');
    $this->post($link)->assertOk()->assertSee('The request was cancelled. Nothing was changed.');

    expect($recovery->fresh()->status)->toBe(AccountRecoveryStatus::Cancelled)
        ->and($recovery->fresh()->cancelled_by)->toBe($this->billing->id)
        ->and($this->customer->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

    Notification::assertSentTo($this->customer, AccountRecoveryCancelled::class);
    Notification::assertSentTo($staff, DatabaseNotification::class);

    // Nothing is left to complete, even after the wait.
    $this->travel(73)->hours();

    expect(fn () => app(AccountRecoveries::class)->complete($recovery, $staff))->toThrow(SecurityProblem::class, 'no longer waiting');
});
