<?php

use App\Legal\CookieList;
use App\Legal\LegalDocuments;
use App\Legal\LegalPdf;
use App\Models\User;
use App\Settings\SettingsRepository;

/*
 * P50: Northname's own legal texts (resources/legal), the cookies page and the contact page.
 */

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->set('billing', 'seller_name', 'Testi Myyjä', null);
    $settings->set('billing', 'seller_address', "Esimerkkikatu 1\n00100 Helsinki", null);
    $settings->set('billing', 'seller_email', 'myyja@example.org', null);
    $settings->set('billing', 'seller_phone', '+358 40 123 4567', null);
});

function legalText(string $html): string
{
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
}

it('shows every text in every language, with nothing left unfilled', function (string $locale) {
    foreach (array_keys(LegalDocuments::ROUTES) as $name) {
        $text = app(LegalDocuments::class)->get($name, $locale);

        $this->get("/{$locale}/{$name}")->assertOk()->assertSee($text->title)->assertSee($text->summary);

        expect(legalText($text->html))->not->toMatch('/(?<![A-Za-z0-9]):[a-z]+_[a-z_]+/')
            ->not->toContain('[[')
            ->not->toContain('{#')
            ->not->toContain('](')
            ->and($text->html)->not->toContain('href="route:')
            ->and($text->sections)->not->toBeEmpty();
    }
})->with(['en', 'fi', 'sv']);

it('has the same sections, facts, links and version in every language', function (string $name) {
    $shape = function (string $locale) use ($name): array {
        $text = (string) file_get_contents(LegalDocuments::path($name, $locale));
        preg_match_all('/\{#([a-z0-9-]+)\}/', $text, $sections);
        preg_match_all('/(?<![A-Za-z]):[a-z]+_[a-z_]+/', $text, $facts);
        preg_match_all('/\(route:([^)]+)\)/', $text, $links);
        preg_match('/^version: (.+)$/m', $text, $version);
        sort($facts[0]);
        sort($links[1]);

        return [
            'version' => $version[1] ?? null,
            'sections' => $sections[1],
            'facts' => $facts[0],
            'links' => $links[1],
            'table rows' => preg_match_all('/^\|/m', $text),
            'points' => preg_match_all('/^(- |\d\. )/m', $text),
        ];
    };

    expect($shape('fi'))->toBe($shape('en'))
        ->and($shape('sv'))->toBe($shape('en'));
})->with(array_keys(LegalDocuments::ROUTES));

it('needs a new version whenever a text changes, because customers accept a version', function (string $name) {
    // After changing a text: raise `version` in all three languages, then scripts\legal\seal.ps1 seals it.
    $sealed = json_decode((string) file_get_contents(resource_path('legal/versions.json')), true);
    $texts = implode('', array_map(fn (string $locale): string => (string) file_get_contents(LegalDocuments::path($name, $locale)), ['en', 'fi', 'sv']));

    expect($sealed[$name] ?? null)->toBe(['version' => app(LegalDocuments::class)->version($name), 'sha256' => hash('sha256', $texts)]);
})->with(array_keys(LegalDocuments::ROUTES));

it('takes names and times from the settings and the configuration', function () {
    config(['northname.support.response_hours' => 36, 'northname.renewals.reminder_days' => [45, 5]]);

    expect(legalText(app(LegalDocuments::class)->get('terms', 'en')->html))
        ->toContain('means Testi Myyjä, trading as Northname, Esimerkkikatu 1, 00100 Helsinki.')
        ->toContain('myyja@example.org, +358 40 123 4567')
        ->toContain('We usually answer within 36 hours')
        ->toContain('We email reminders 45 and 5 days before')
        ->toContain('14 days before it expires (21 days for .ax)')
        ->toContain('No VAT is charged, because we aren’t registered for it.');

    app(SettingsRepository::class)->set('billing', 'vat_enabled', true, null);

    expect(legalText(app(LegalDocuments::class)->get('terms', 'fi')->html))->toContain('Arvonlisävero lisätään tarvittaessa');
});

it('shows the pages before the seller’s details are filled in, and never as HTML when they are', function () {
    $settings = app(SettingsRepository::class);

    foreach (['seller_name', 'seller_address', 'seller_email', 'seller_phone'] as $key) {
        $settings->forget('billing', $key, null);
    }

    foreach (['terms', 'refunds', 'privacy', 'contact'] as $page) {
        $this->get("/en/{$page}")->assertOk();
    }

    $settings->set('billing', 'seller_name', '<script>alert(1)</script> & Co', null);

    $this->get('/en/terms')->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; &amp; Co', false);
});

it('says that a text is a draft until a lawyer has checked it', function () {
    $this->get('/en/terms')->assertSee('This is a draft. A lawyer hasn’t checked it yet.');

    config(['northname.legal.reviewed' => true]);

    $this->get('/en/terms')->assertDontSee('This is a draft.');
});

it('lists every cookie the site sets, and no others', function () {
    $user = User::factory()->create();
    $set = [];

    $responses = [
        ...array_map(fn (string $path) => $this->get($path), ['/en', '/en/cookies', '/en/withdraw', '/login']),
        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => '1']),
    ];

    foreach ($responses as $response) {
        foreach ($response->headers->getCookies() as $cookie) {
            $set[$cookie->getName()] = true;
        }
    }

    foreach (array_keys($set) as $name) {
        expect(CookieList::knows($name))->toBeTrue("The cookie {$name} is missing from App\\Legal\\CookieList.");
    }

    foreach (CookieList::all() as ['name' => $name]) {
        $found = array_filter(array_keys($set), fn (string $cookie): bool => str_starts_with($cookie, rtrim($name, '…')));

        expect($found)->not->toBeEmpty("The site never set {$name}.");
        $this->get('/en/cookies')->assertSee($name);
    }
});

it('links every legal page and the withdrawal function from the footer of every page', function (string $locale) {
    $page = $this->get("/{$locale}/cart")->assertOk();

    foreach (['terms', 'refunds', 'privacy', 'cookies', 'contact', 'withdraw', 'abuse', 'domain-rules', 'prices'] as $path) {
        $page->assertSee('href="'.url("/{$locale}/{$path}").'"', false);
    }

    $this->get("/{$locale}/abuse")->assertSee('href="'.url("/{$locale}/abuse-policy").'"', false);
})->with(['en', 'fi', 'sv']);

it('says who runs Northname, how to complain and where the authorities reach us', function (string $locale, string $board, string $act) {
    $this->get("/{$locale}/contact")
        ->assertOk()
        ->assertSee('Testi Myyjä')
        ->assertSee('Esimerkkikatu 1, 00100 Helsinki')
        ->assertSee('href="mailto:myyja@example.org"', false)
        ->assertSee('href="tel:+358401234567"', false)
        ->assertSee($board)
        ->assertSee($act)
        ->assertSee('href="'.url("/{$locale}/support").'"', false);
})->with([
    ['en', 'Consumer Disputes Board', 'Digital Services Act'],
    ['fi', 'Kuluttajariitalautakunta', 'digipalvelusäädös'],
    ['sv', 'Konsumenttvistenämnden', 'förordningen om digitala tjänster'],
]);

it('tells somebody creating an account which terms and which policy apply', function () {
    $this->get('/register')
        ->assertOk()
        ->assertSee('By creating an account you accept our terms.')
        ->assertSee('href="'.url('/en/terms').'"', false)
        ->assertSee('href="'.url('/en/privacy').'"', false);
});

it('makes one PDF of the terms and the instructions on withdrawal, in each language', function () {
    $pdfs = array_map(fn (string $locale): string => app(LegalPdf::class)->render($locale), ['en', 'fi', 'sv']);

    foreach ($pdfs as $pdf) {
        expect($pdf)->toStartWith('%PDF-')->and(strlen($pdf))->toBeGreaterThan(20000);
    }

    expect(array_unique($pdfs))->toHaveCount(3)
        ->and(app(LegalPdf::class)->fileName())->toBe('northname-'.app(LegalDocuments::class)->version('terms').'.pdf');
});
