<?php

use App\Support\Localization\TranslationAudit;

/*
 * The CI check for translations (P12): every customer-facing text needs Finnish and Swedish. When this fails, the
 * message lists the keys to add to lang/fi.json, lang/sv.json or lang/{fi,sv}/*.php. A pull request may leave them to others.
 */

it('finds the texts used in customer-facing code', function () {
    expect(app(TranslationAudit::class)->usedKeys())
        ->toContain('Sign in', 'Hello, :name', 'New sign-in to your :brand account', 'Verify Email Address', 'The provided password was incorrect.');
});

it('has a Finnish and Swedish translation for every customer-facing text', function () {
    $missing = app(TranslationAudit::class)->missing();

    if (translationsMayComeLater() && array_filter($missing) !== []) {
        $this->markTestSkipped('Still to be translated: '.json_encode(array_filter($missing), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    foreach ($missing as $locale => $keys) {
        expect($keys)->toBe([], "Missing {$locale} translations:\n".implode("\n", $keys));
    }
});

it('lists what is still to be translated, for whoever adds a language', function () {
    config(['northname.locales.et' => ['name' => 'Eesti', 'intl' => 'et_EE']]);

    $this->artisan('translations:missing', ['locale' => 'et'])
        ->expectsOutputToContain('Estonian: ')
        ->expectsOutputToContain('  "Sign in"')
        ->expectsOutputToContain('  "validation.required"')
        ->assertSuccessful();

    $this->artisan('translations:missing', ['locale' => 'xx'])->assertExitCode(2);
});

it('never writes the shop’s name or domain into a text customers read', function () {
    // The name is :brand (App\Support\Brand), the domain and the nameservers come from the configuration (P75).
    expect(app(TranslationAudit::class)->named())->toBe([]);
});

it('keeps every :placeholder in translations', function () {
    foreach (app(TranslationAudit::class)->placeholderProblems() as $locale => $keys) {
        expect($keys)->toBe([], "{$locale} translations that lose a placeholder:\n".implode("\n", $keys));
    }
});
