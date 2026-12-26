<?php

use App\Enums\AccountRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AddedToAccount;
use App\Registry\BackendManager;
use Illuminate\Support\Facades\Notification;

// The team page asks for the password first (P51).
beforeEach(fn () => $this->withSession(['auth.password_confirmed_at' => time()]));

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

it('adds someone with a Northname account to the team, and tells them', function () {
    [$owner, $account] = clientAreaDomain($this->registry);
    $colleague = User::factory()->create(['email' => 'kollega@example.com']);

    $this->actingAs($owner)->post(route('account.team.store'), ['email' => ' Kollega@Example.com ', 'role' => 'billing'])
        ->assertRedirect(route('account.team'))
        ->assertSessionHasNoErrors();

    expect($colleague->roleIn($account))->toBe(AccountRole::Billing)
        ->and(AuditLog::query()->where('event', 'account.member_added')->where('user_id', $owner->id)->exists())->toBeTrue();

    Notification::assertSentTo($colleague, AddedToAccount::class, function (AddedToAccount $notification) use ($colleague) {
        return str_contains(implode("\n", $notification->toMail($colleague)->introLines), 'as Billing');
    });

    $this->actingAs($owner)->get(route('account.team'))
        ->assertOk()
        ->assertSee('kollega@example.com');
});

it('refuses people without an account, people already in it, and members who are not owners', function () {
    [$owner, $account] = clientAreaDomain($this->registry);
    $unverified = User::factory()->unverified()->create();
    $staff = User::factory()->staff()->create();

    foreach (['nobody@example.com', $unverified->email, $staff->email, $owner->email] as $email) {
        $this->actingAs($owner)->post(route('account.team.store'), ['email' => $email, 'role' => 'technical'])
            ->assertSessionHasErrorsIn('addMember', ['email']);
    }

    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($technical)->get(route('account.team'))->assertOk()->assertDontSee('Add to the account');
    $this->actingAs($technical)->post(route('account.team.store'), ['email' => User::factory()->create()->email, 'role' => 'owner'])
        ->assertSessionHasErrorsIn('addMember', ['email']);

    expect($account->users()->count())->toBe(2);
});

it('changes roles, but never leaves an account without an owner', function () {
    [$owner, $account] = clientAreaDomain($this->registry);
    $member = User::factory()->create();
    $account->users()->attach($member->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($owner)->put(route('account.team.update', $member), ['role' => 'owner'])->assertSessionHasNoErrors();

    expect($member->roleIn($account))->toBe(AccountRole::Owner);

    $this->actingAs($owner)->put(route('account.team.update', $owner), ['role' => 'billing'])->assertSessionHasNoErrors();

    // The member is now the only owner: they can't step down or leave until someone else is an owner.
    $this->actingAs($member)->put(route('account.team.update', $member), ['role' => 'technical'])
        ->assertSessionHasErrorsIn('team', ['member']);
    $this->actingAs($member)->delete(route('account.team.destroy', $member))
        ->assertSessionHasErrorsIn('team', ['member']);

    expect($member->roleIn($account))->toBe(AccountRole::Owner)
        ->and(AuditLog::query()->where('event', 'account.member_role_changed')->count())->toBe(2);
});

it('lets an owner remove someone, and anyone leave', function () {
    [$owner, $account] = clientAreaDomain($this->registry);
    $leaver = User::factory()->create();
    $removed = User::factory()->create();
    $account->users()->attach($leaver->id, ['role' => AccountRole::Billing->value]);
    $account->users()->attach($removed->id, ['role' => AccountRole::Technical->value]);

    // A billing member can't remove anyone else.
    $this->actingAs($leaver)->delete(route('account.team.destroy', $removed))->assertSessionHasErrorsIn('team', ['member']);

    $this->actingAs($owner)->delete(route('account.team.destroy', $removed))->assertRedirect(route('account.team'));
    $this->actingAs($leaver)->delete(route('account.team.destroy', $leaver))->assertRedirect(route('account'));

    expect($account->users()->pluck('users.id')->all())->toBe([$owner->id])
        ->and(AuditLog::query()->where('event', 'account.member_removed')->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'account.member_left')->count())->toBe(1);
});
