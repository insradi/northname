<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

it('forbids customers from the admin panel', function () {
    $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
});

it('sends staff without two-factor authentication to set it up first', function () {
    $staff = User::factory()->staff()->create();

    $response = $this->actingAs($staff)->get('/admin');

    $response->assertRedirect();
    expect((string) $response->headers->get('Location'))->not->toEndWith('/admin');
});

it('lets staff with two-factor authentication into the panel', function () {
    $staff = User::factory()->staff()->withAppAuthentication()->create();

    $this->actingAs($staff)->get('/admin')->assertOk();
});

it('only lets staff with two-factor authentication open Horizon', function () {
    $customer = User::factory()->create();
    $staffWithoutTwoFactor = User::factory()->staff()->create();
    $staff = User::factory()->staff()->withAppAuthentication()->create();

    expect(Gate::forUser($customer)->allows('viewHorizon'))->toBeFalse()
        ->and(Gate::forUser($staffWithoutTwoFactor)->allows('viewHorizon'))->toBeFalse()
        ->and(Gate::forUser($staff)->allows('viewHorizon'))->toBeTrue();
});

it('creates a verified staff user and prints a one-time password link', function () {
    $this->artisan('northname:staff-invite', ['email' => 'Admin@Northname.example'])
        ->expectsOutputToContain('password-reset')
        ->assertSuccessful();

    $staff = User::query()->where('email', 'admin@northname.example')->firstOrFail();

    expect($staff->is_staff)->toBeTrue()
        ->and($staff->hasVerifiedEmail())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'staff.created')->where('user_id', $staff->id)->exists())->toBeTrue();
});

it('promotes an existing user without changing their password', function () {
    $user = User::factory()->create(['email' => 'someone@northname.example']);
    $passwordHash = $user->password;

    $this->artisan('northname:staff-invite', ['email' => 'someone@northname.example'])->assertSuccessful();

    expect($user->refresh()->is_staff)->toBeTrue()
        ->and($user->password)->toBe($passwordHash);
});

it('refuses an invalid email address', function () {
    $this->artisan('northname:staff-invite', ['email' => 'not-an-email'])->assertFailed();
});
