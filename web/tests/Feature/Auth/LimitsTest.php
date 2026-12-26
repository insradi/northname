<?php

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\IdentityCheck;
use App\Models\User;
use Illuminate\Support\Facades\Route;

it('counts the presses of each button by itself', function () {
    Route::middleware(['web', 'auth', 'throttle:2,1'])->group(function () {
        Route::post('/limits/one', fn () => 'one')->name('limits.one');
        Route::post('/limits/two', fn () => 'two')->name('limits.two');
    });
    $this->actingAs(User::factory()->create());

    foreach ([200, 200, 429] as $status) {
        $this->post('/limits/one')->assertStatus($status);
    }

    $this->post('/limits/two')->assertOk();
    $this->post('/user/confirm-password', ['password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
});

it('counts apart for visitors at different addresses, and together for one', function () {
    Route::middleware('throttle:1,1')->get('/limits/visitors', fn () => 'ok')->name('limits.visitors');

    $this->get('/limits/visitors')->assertOk();
    $this->get('/limits/visitors')->assertTooManyRequests();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get('/limits/visitors')->assertOk();
});

it('lets nobody try more passwords by spelling an address in several ways', function () {
    User::factory()->create(['email' => 'jose@example.com']);

    // The database takes all of these for one address.
    foreach (['jose@example.com', 'JOSE@example.com', "jose\u{200B}@example.com", "j\u{200B}ose@example.com", 'josé@example.com'] as $spelling) {
        $this->post('/login', ['email' => $spelling, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
    }

    $this->post('/login', ['email' => "jo\u{200B}se@example.com", 'password' => 'password'])->assertTooManyRequests();
    $this->assertGuest();
});

it('counts wrong passwords together, whichever page asks for one', function () {
    $user = User::factory()->create();
    $check = app(IdentityCheck::class);

    foreach (range(1, 5) as $try) {
        expect(fn () => $check->verify($user, "guess {$try}", null))->toThrow(ClientAreaProblem::class, 'That password is not right.');
    }

    expect(fn () => $check->verify($user, 'password', null))->toThrow(ClientAreaProblem::class, 'Too many wrong tries.');

    $this->travel(61)->seconds();
    $check->verify($user, 'password', null);
});
