<?php

use App\Demo\DemoMailbox;
use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\DemoEmail;
use App\Models\Domain;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Security\SecurityAlerts;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mime\Email;

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Maija Meikäläinen', 'email' => 'maija@example.com', 'password' => 'a-long-old-password']);
    $this->account = Account::factory()->hasAttached($this->user, ['role' => AccountRole::Owner->value])->create(['name' => 'Kauppa']);
});

it('leads to our own address, whatever name a request comes in under', function () {
    Notification::fake();

    $this->withServerVariables(['HTTP_HOST' => 'evil.example'])->post('http://evil.example/forgot-password', ['email' => 'maija@example.com']);

    Notification::assertSentTo($this->user, ResetPassword::class, function (ResetPassword $email): bool {
        $link = $email->toMail($this->user)->actionUrl;

        return str_starts_with($link, 'http://localhost/reset-password/') && ! str_contains($link, 'evil');
    });
    // What leads anywhere: links, scripts, styles, pictures, forms and what search engines read.
    preg_match_all('/(?:href|src|action|content)="[^"]*evil\.example[^"]*"/', (string) $this->get('http://evil.example/en')->getContent(), $found);
    expect($found[0])->toBe([]);
});

it('wants the password before it takes another email address, and tells the old one', function () {
    Notification::fake();
    $this->actingAs($this->user);
    $change = fn (array $more = []) => $this->put('/user/profile-information', ['name' => 'Maija', 'email' => 'thief@example.net', ...$more]);

    $change()->assertSessionHasErrorsIn('updateProfileInformation', ['identity_password']);
    $change(['identity_password' => 'wrong'])->assertSessionHasErrorsIn('updateProfileInformation', ['identity_password']);
    expect($this->user->refresh()->email)->toBe('maija@example.com');
    Notification::assertNothingSent();

    $change(['identity_password' => 'a-long-old-password'])->assertSessionHasNoErrors();
    expect($this->user->refresh()->email)->toBe('thief@example.net')->and($this->user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentOnDemand(SecurityAlert::class, fn (SecurityAlert $alert, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'maija@example.com'
        && $alert->kind === SecurityAlerts::EMAIL_CHANGED && $alert->details['to'] === 'thief@example.net');
});

it('changes a name without asking', function () {
    $this->actingAs($this->user)->put('/user/profile-information', ['name' => 'Maija M.', 'email' => 'maija@example.com'])->assertSessionHasNoErrors();

    expect($this->user->refresh()->name)->toBe('Maija M.');
});

it('tells the other people of the account about a new address too', function () {
    Notification::fake();
    $colleague = User::factory()->create();
    $bookkeeper = User::factory()->create();
    $this->account->users()->attach($colleague, ['role' => AccountRole::Technical->value]);
    $this->account->users()->attach($bookkeeper, ['role' => AccountRole::Billing->value]);

    $this->actingAs($this->user)->put('/user/profile-information', ['name' => 'Maija', 'email' => 'new@example.com', 'identity_password' => 'a-long-old-password']);

    Notification::assertSentTo($colleague, SecurityAlert::class);
    Notification::assertNotSentTo([$this->user, $bookkeeper], SecurityAlert::class);
});

it('signs everybody out who had the old password', function () {
    Notification::fake();
    $this->post('/login', ['email' => 'maija@example.com', 'password' => 'a-long-old-password'])->assertRedirect();
    $this->get('/account')->assertOk();

    // Somewhere else the password is changed.
    $this->user->forceFill(['password' => Hash::make('a-long-new-password')])->save();
    $this->app['auth']->forgetGuards();

    $this->get('/account')->assertRedirect('/login');
});

it('stays signed in where the password was changed, and says that it was', function () {
    Notification::fake();
    $this->post('/login', ['email' => 'maija@example.com', 'password' => 'a-long-old-password']);
    $this->put('/user/password', ['current_password' => 'a-long-old-password', 'password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password'])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($this->user, SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::PASSWORD_CHANGED);
    expect(AuditLog::query()->where('event', 'user.password_changed')->where('user_id', $this->user->id)->exists())->toBeTrue();

    $this->app['auth']->forgetGuards();
    $this->get('/account')->assertOk();
});

it('asks for the password before showing or changing who is in an account', function () {
    $this->actingAs($this->user);

    $this->get('/account/team')->assertRedirect('/user/confirm-password');
    $this->post('/account/team', ['email' => 'x@example.com', 'role' => 'owner'])->assertRedirect('/user/confirm-password');
    $this->post('/user/confirm-password', ['password' => 'a-long-old-password']);
    $this->get('/account/team')->assertOk();
});

it('tells the owners who came into the account', function () {
    Notification::fake();
    $other = User::factory()->create(['email' => 'other@example.com']);
    $this->account->users()->attach($other, ['role' => AccountRole::Owner->value]);
    $new = User::factory()->create(['name' => 'Uusi Omistaja', 'email' => 'new@example.com']);

    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/account/team', ['email' => 'new@example.com', 'role' => 'owner'])->assertSessionHasNoErrors();

    $isAbout = fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::MEMBER_ADDED && $alert->details['email'] === 'new@example.com' && $alert->details['role'] === 'owner';
    Notification::assertSentTo([$this->user, $other], SecurityAlert::class, $isAbout);
    Notification::assertNotSentTo($new, SecurityAlert::class);
});

it('stops guesses at one account from many places, but not whoever was there before', function () {
    $this->user->forceFill(['last_login_ip' => '2001:db8:1:2::77'])->save();
    $try = fn (string $ip, string $password = 'wrong') => $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => 'maija@example.com', 'password' => $password]);

    foreach (range(1, 30) as $place) {
        $try("203.0.113.{$place}")->assertStatus(302);
    }

    $try('203.0.113.200')->assertStatus(429);
    // Another address in the network she signed in from last.
    $try('2001:db8:1:2::abcd', 'a-long-old-password')->assertRedirect('/account');
});

it('counts a whole IPv6 network as one visitor', function () {
    foreach (range(1, 5) as $address) {
        $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:9:9::{$address}"])->post('/login', ['email' => 'maija@example.com', 'password' => 'wrong'])->assertStatus(302);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:9:9:ffff::1'])->post('/login', ['email' => 'maija@example.com', 'password' => 'wrong'])->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:9:8::1'])->post('/login', ['email' => 'maija@example.com', 'password' => 'wrong'])->assertStatus(302);
});

it('keeps what was typed out of the log when it is no address', function () {
    $this->post('/login', ['email' => 'my-secret-password', 'password' => 'x']);
    $this->post('/login', ['email' => 'Maija@Example.com', 'password' => 'wrong']);

    expect(AuditLog::query()->where('event', 'auth.failed')->orderBy('id')->get()->pluck('context.email')->all())->toBe(['(not an email address)', 'maija@example.com']);
});

it('says so when a page belongs to another account', function () {
    $host = User::factory()->create();
    $theirs = Account::factory()->hasAttached($host, ['role' => AccountRole::Owner->value])->create(['name' => 'Somebody Else Ltd']);
    $theirs->users()->attach($this->user, ['role' => AccountRole::Owner->value]);
    $domain = Domain::factory()->for($theirs)->create();

    $this->actingAs($this->user)->get('/en/cart')->assertSee('You are ordering for the account Kauppa.');
    $this->get("/account/domains/{$domain->name}")->assertOk()->assertSee('You are now working in Somebody Else Ltd.');
    $this->get("/account/domains/{$domain->name}")->assertDontSee('You are now working in');
    $this->get('/en/cart')->assertSee('You are ordering for the account Somebody Else Ltd.');
});

it('keeps mail to staff out of a demo’s mailbox, which everybody can read', function () {
    User::factory()->staff()->create(['email' => 'owner@example.com']);
    $email = fn (string $to): Email => (new Email)->from('shop@example.com')->to($to)->subject('Choose a new password')->text('A link');

    (new DemoMailbox)->send($email('Owner@example.com'));
    expect(DemoEmail::query()->count())->toBe(0);

    (new DemoMailbox)->send($email('visitor@example.com'));
    expect(DemoEmail::query()->pluck('recipient')->all())->toBe(['visitor@example.com']);
});
