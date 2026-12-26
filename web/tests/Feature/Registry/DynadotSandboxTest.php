<?php

use App\Registry\Dynadot\DynadotApi;
use App\Registry\Dynadot\DynadotBackend;
use App\Settings\Groups\RegistrySettings;
use App\Settings\MissingSettingException;

/*
 * Contract tests against Dynadot's real sandbox. Off by default: they need the sandbox key in Admin → Settings and
 * an IP Dynadot allows, so they only run on server with DYNADOT_SANDBOX_TESTS=1. Everything else uses the recorded
 * fixtures in DynadotBackendTest.
 */
beforeEach(function () {
    if (env('DYNADOT_SANDBOX_TESTS') !== '1') {
        test()->markTestSkipped('Set DYNADOT_SANDBOX_TESTS=1 on server to run the Dynadot sandbox tests.');
    }

    try {
        $settings = app(RegistrySettings::class);
        $settings->dynadotApiKey();
    } catch (MissingSettingException $exception) {
        test()->markTestSkipped($exception->getMessage());
    }

    if (! $settings->dynadotSandbox()) {
        test()->markTestSkipped('Settings point at the Dynadot production API; refusing to run tests against it.');
    }
});

it('answers a price list in euros', function () {
    $payload = app(DynadotApi::class)->call('tld_price', ['currency' => 'EUR', 'count_per_page' => '5']);

    expect($payload['Currency'] ?? null)->toBe('EUR')
        ->and($payload['TldPrice'] ?? [])->not->toBeEmpty()
        ->and($payload['TldPrice'][0]['Price']['Register'] ?? null)->toBeNumeric()
        // Whether the ending allows WHOIS privacy (P67).
        ->and($payload['TldPrice'][0]['Privacy'] ?? null)->toBeIn(['Yes', 'No']);
});

it('checks a free and a taken name', function () {
    $results = app(DynadotBackend::class)->check(['northname-contract-'.bin2hex(random_bytes(4)).'.com', 'google.com']);

    expect($results['google.com']->available ?? null)->toBeFalse()
        ->and(collect($results)->first(fn ($availability): bool => $availability->available))->not->toBeNull();
});

it('lists the domains in the account', function () {
    expect(app(DynadotBackend::class)->listDomains())->toBeArray();
});
