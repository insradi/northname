<?php

use App\Models\User;
use App\Settings\Groups\EmailSettings;
use App\Settings\Groups\PaymentSettings;
use App\Settings\Groups\RegistrySettings;
use App\Settings\MissingSettingException;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

it('stores every value encrypted and reads it back with its type', function () {
    $settings = app(SettingsRepository::class);
    $admin = User::factory()->staff()->create();

    $settings->set('registries', 'dynadot_api_key', 'dyn-SECRET-abcdef-9876', $admin, secret: true);
    $settings->set('registries', 'dynadot_sandbox', false, $admin);
    $settings->set('registries', 'fi_epp_port', 700, $admin);

    $raw = DB::table('settings')->pluck('value')->implode(' ');

    expect($raw)->not->toContain('dyn-SECRET-abcdef-9876')
        ->and($settings->get('registries', 'dynadot_api_key'))->toBe('dyn-SECRET-abcdef-9876')
        ->and($settings->get('registries', 'dynadot_sandbox'))->toBeFalse()
        ->and($settings->get('registries', 'fi_epp_port'))->toBe(700)
        ->and($settings->meta('registries', 'dynadot_api_key')['fingerprint'] ?? null)->toBe('…9876')
        ->and($settings->meta('registries', 'dynadot_api_key')['updated_by'] ?? null)->toBe($admin->id);
});

it('keeps only ciphertext in the cache', function () {
    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'paypal_client_secret', 'PAYPAL-SECRET-VALUE-1234', null, secret: true);
    $settings->flush();

    $settings->get('payments', 'paypal_client_secret');

    expect(serialize(Cache::get('northname.settings.rows')))->not->toContain('PAYPAL-SECRET-VALUE-1234');
});

it('does not fingerprint short secrets', function () {
    $settings = app(SettingsRepository::class);
    $settings->set('email', 'smtp_password', 'short', null, secret: true);

    expect($settings->meta('email', 'smtp_password')['fingerprint'] ?? null)->toBe('…');
});

it('falls back to defaults and explains exactly where to enter a missing setting', function () {
    $registries = app(RegistrySettings::class);

    expect($registries->dynadotSandbox())->toBeTrue()
        ->and($registries->fiEppPort())->toBe(700)
        ->and(fn () => $registries->dynadotApiKey())->toThrow(
            MissingSettingException::class,
            'Dynadot API key is not set. Enter it in Admin → Settings → Registries.',
        );
});

it('lists the required settings that are still empty, per section', function () {
    $payments = app(PaymentSettings::class);
    app(SettingsRepository::class)->set('payments', 'paypal_client_id', 'client-id', null);

    expect($payments->missingRequired(PaymentSettings::PAYPAL))->toBe(['Client secret'])
        ->and(app(RegistrySettings::class)->missingRequired('Traficom EPP (.fi)'))->toBe(['Registrar ID', 'EPP username']);
});

it('applies SMTP settings when mail is used, not at boot', function () {
    $settings = app(SettingsRepository::class);
    $settings->set('email', 'mailer', 'smtp', null);
    $settings->set('email', 'smtp_host', 'smtp.example.net', null);
    $settings->set('email', 'smtp_port', 465, null);
    $settings->set('email', 'smtp_encryption', 'ssl', null);
    $settings->set('email', 'smtp_password', 'MAIL-PASSWORD-123456', null, secret: true);
    app()->forgetInstance('mail.manager');

    app('mail.manager');

    // Every email goes through the guarded transport (P44), with SMTP underneath.
    expect(config('mail.default'))->toBe('northname')
        ->and(config('mail.mailers.northname.inner'))->toBe('smtp')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.example.net')
        ->and(config('mail.mailers.smtp.port'))->toBe(465)
        ->and(config('mail.mailers.smtp.scheme'))->toBe('smtps')
        ->and(app(EmailSettings::class)->fromAddress())->toBe('noreply@northname.example');
});

it('shows staff where to set a missing setting, and customers a neutral 503', function () {
    Route::get('/_test/needs-dynadot', fn () => app(RegistrySettings::class)->dynadotApiKey())->middleware('web');

    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create())
        ->get('/_test/needs-dynadot')
        ->assertStatus(503)
        ->assertSee('Admin → Settings → Registries');

    $this->actingAs(User::factory()->create())
        ->get('/_test/needs-dynadot')
        ->assertStatus(503)
        ->assertDontSee('Dynadot');
});
