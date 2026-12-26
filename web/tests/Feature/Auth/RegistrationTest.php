<?php

use App\Enums\AccountRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

it('registers a customer with a personal account they own', function () {
    Notification::fake();

    $this->post('/register', [
        'name' => 'Aino Virtanen',
        'email' => 'Aino@Example.com',
        'password' => 'correct-horse-battery-staple',
        'password_confirmation' => 'correct-horse-battery-staple',
    ])->assertRedirect('/account');

    $user = User::query()->where('email', 'aino@example.com')->firstOrFail();
    $account = $user->accounts()->firstOrFail();

    expect($user->is_staff)->toBeFalse()
        ->and($user->roleIn($account))->toBe(AccountRole::Owner)
        ->and(AuditLog::query()->where('event', 'user.registered')->where('user_id', $user->id)->exists())->toBeTrue();

    Notification::assertSentTo($user, VerifyEmail::class);
});

it('keeps unverified customers out of the account area', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get('/account')->assertRedirect('/email/verify');
});

it('shows the account area to verified customers', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/account')->assertOk()->assertSee($user->email);
});
