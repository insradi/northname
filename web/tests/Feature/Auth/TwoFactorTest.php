<?php

use App\Models\AuditLog;
use App\Models\User;

it('lets a customer turn on two-factor authentication and confirm it with a code', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post('/user/two-factor-authentication')
        ->assertRedirect();

    $user->refresh();
    expect($user->two_factor_secret)->not->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post('/user/confirmed-two-factor-authentication', ['code' => currentTwoFactorCode($user)])
        ->assertRedirect();

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and(AuditLog::query()->where('event', 'two_factor.confirmed')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('asks for a code after the password and signs in with a valid one', function () {
    $user = customerWithTwoFactor();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
    $this->assertGuest();

    $this->post('/two-factor-challenge', ['code' => currentTwoFactorCode($user)])->assertRedirect('/account');

    $this->assertAuthenticatedAs($user);
});

it('rejects a wrong code', function () {
    $user = customerWithTwoFactor();

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    $this->post('/two-factor-challenge', ['code' => '000000']);

    $this->assertGuest();
});

it('accepts a recovery code exactly once', function () {
    $user = customerWithTwoFactor(['aaaaaaaaaa-bbbbbbbbbb', 'cccccccccc-dddddddddd']);

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    $this->post('/two-factor-challenge', ['recovery_code' => 'aaaaaaaaaa-bbbbbbbbbb'])->assertRedirect('/account');

    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->recoveryCodes())->not->toContain('aaaaaaaaaa-bbbbbbbbbb')
        ->and(AuditLog::query()->where('event', 'two_factor.recovery_code_used')->exists())->toBeTrue();
});

it('asks for the password again before opening the security page', function () {
    $this->actingAs(User::factory()->create())->get('/account/security')->assertRedirect('/user/confirm-password');
});
