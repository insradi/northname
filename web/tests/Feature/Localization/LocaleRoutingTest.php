<?php

use App\Models\User;
use App\Notifications\NewSignIn;
use App\Support\Localization\Locales;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Notification;

it('picks the language for / from the browser, and a remembered choice over that', function () {
    $this->get('/', ['Accept-Language' => 'fi-FI,fi;q=0.9,en;q=0.5'])->assertRedirect('/fi');
    $this->get('/', ['Accept-Language' => 'de-DE,de;q=0.9'])->assertRedirect('/en');
    $this->withUnencryptedCookie(Locales::COOKIE, 'sv')->get('/', ['Accept-Language' => 'fi-FI'])->assertRedirect('/sv');
});

it('uses the signed-in customer language when nothing is remembered in the browser', function () {
    $this->actingAs(User::factory()->create(['locale' => 'fi']))
        ->get('/', ['Accept-Language' => 'sv-FI'])
        ->assertRedirect('/fi');
});

it('renders public pages in the language of the URL, with alternates for every language', function () {
    $response = $this->get('/fi')->assertOk();

    $response->assertSee('<html lang="fi">', false)
        ->assertSee('Verkkotunnukset Suomeen, Ahvenanmaalle ja maailmalle')
        ->assertSee('<link rel="alternate" hreflang="en" href="'.url('/en').'">', false)
        ->assertSee('<link rel="alternate" hreflang="sv" href="'.url('/sv').'">', false)
        ->assertSee('<link rel="alternate" hreflang="x-default" href="'.url('/').'">', false)
        ->assertCookie(Locales::COOKIE, 'fi', false);

    $this->get('/sv')->assertOk()->assertSee('Domännamn för Finland, Åland och världen');
    $this->get('/de')->assertNotFound();
});

it('uses the remembered language on pages without a language prefix', function () {
    $this->withUnencryptedCookie(Locales::COOKIE, 'fi')->get('/login')
        ->assertOk()
        ->assertSee('Kirjaudu sisään')
        ->assertDontSee('<link rel="alternate"', false);
});

it('shows validation errors in the visitor language', function () {
    $this->withUnencryptedCookie(Locales::COOKIE, 'sv')
        ->post('/register', ['name' => '', 'email' => 'not-an-email', 'password' => 'x', 'password_confirmation' => 'y'])
        ->assertSessionHasErrors(['name' => 'Fältet namn är obligatoriskt.']);
});

it('switches language, returns to the same page and saves the choice for emails', function () {
    $user = User::factory()->create(['locale' => 'en']);

    $this->actingAs($user)
        ->get('/language/sv?redirect=/fi')
        ->assertRedirect('/sv')
        ->assertCookie(Locales::COOKIE, 'sv', false);

    $this->get('/language/fi?redirect=/account/security')->assertRedirect('/account/security');

    expect($user->fresh()?->locale)->toBe('fi')
        ->and($user->fresh()?->preferredLocale())->toBe('fi');
});

it('never redirects to another site from the language switcher', function (string $redirect) {
    $this->get('/language/fi?redirect='.urlencode($redirect))->assertRedirect('/fi');
})->with(['//evil.example/phish', 'https://evil.example/', '/\\evil.example', 'javascript:alert(1)']);

it('sends customer emails in the language the customer chose', function () {
    Notification::fake();
    $user = User::factory()->create(['locale' => 'sv']);

    $user->notify(new NewSignIn('192.0.2.10', 'Firefox'));

    Notification::assertSentTo($user, NewSignIn::class, fn ($notification, $channels, $notifiable, $locale) => $locale === 'sv');

    App::setLocale('fi');

    expect((new NewSignIn('192.0.2.10', 'Firefox'))->toMail($user)->subject)->toBe('Uusi kirjautuminen Northname-tilillesi');
});

it('keeps the admin panel in English', function () {
    $staff = User::factory()->staff()->withAppAuthentication()->create(['locale' => 'fi']);

    $this->withUnencryptedCookie(Locales::COOKIE, 'fi')
        ->actingAs($staff)
        ->get('/admin/settings/registries')
        ->assertOk()
        ->assertSee('Save changes');
});
