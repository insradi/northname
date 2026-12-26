<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\NewSignIn;
use Illuminate\Support\Facades\Notification;

it('signs a customer in and records it', function () {
    $user = User::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/account');

    $this->assertAuthenticatedAs($user);
    expect(AuditLog::query()->where('event', 'auth.login')->where('user_id', $user->id)->exists())->toBeTrue()
        ->and($user->refresh()->last_login_ip)->toBe('127.0.0.1');
});

it('records failed sign-ins and blocks the sixth attempt within a minute', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
    }

    $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertTooManyRequests();

    $this->assertGuest();
    expect(AuditLog::query()->where('event', 'auth.failed')->count())->toBe(5);
});

it('does not let staff sign in through the customer login', function () {
    $staff = User::factory()->staff()->withAppAuthentication()->create();

    $this->post('/login', ['email' => $staff->email, 'password' => 'password'])->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('emails the user after a sign-in from a new IP address', function () {
    Notification::fake();
    $user = User::factory()->create(['last_login_ip' => '203.0.113.9']);

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    Notification::assertSentTo($user, NewSignIn::class);
});

it('does not email after a sign-in from the same IP address or the very first sign-in', function () {
    Notification::fake();
    $returning = User::factory()->create(['last_login_ip' => '127.0.0.1']);
    $first = User::factory()->create();

    $this->post('/login', ['email' => $returning->email, 'password' => 'password']);
    $this->post('/logout');
    $this->post('/login', ['email' => $first->email, 'password' => 'password']);

    Notification::assertNothingSent();
});
