<?php

use App\Filament\Pages\Settings\ManageBackupSettings;
use App\Filament\Pages\Settings\ManageForwardingSettings;
use App\Filament\Pages\Settings\ManagePaymentSettings;
use App\Filament\Pages\Settings\ManageRegistrySettings;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Settings\Groups\BackupSettings;
use App\Settings\Groups\ForwardingSettings;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/**
 * An authenticator code for the given 30-second step (0 = now). Saves block code reuse, so a test that confirms
 * more than once uses the next steps, which are still inside the accepted window.
 */
function settingsCode(User $user, int $step = 0): string
{
    $google2fa = app(Google2FA::class);

    return $google2fa->oathTotp((string) $user->getAppAuthenticationSecret(), $google2fa->getTimestamp() + $step);
}

beforeEach(function () {
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('shows the settings pages only to staff who have set up two-factor authentication', function () {
    foreach (['registries', 'payments', 'email', 'backups', 'billing'] as $slug) {
        $this->get("/admin/settings/{$slug}")->assertOk();
    }

    $this->actingAs(User::factory()->create())->get('/admin/settings/payments')->assertForbidden();
    $this->actingAs(User::factory()->staff()->create())->get('/admin/settings/payments')->assertRedirect();
});

it('saves only with a valid authenticator code, stores values encrypted, and audits key names without values', function () {
    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['dynadot_api_key' => 'DYNADOT-KEY-abcdef-123456', 'fi_epp_registrar_id' => 'NN-REG-1'])
        ->callAction('save', data: ['code' => '000000'])
        ->assertNotified();

    expect(app(SettingsRepository::class)->has('registries', 'dynadot_api_key'))->toBeFalse();

    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['dynadot_api_key' => 'DYNADOT-KEY-abcdef-123456', 'fi_epp_registrar_id' => 'NN-REG-1'])
        ->callAction('save', data: ['code' => settingsCode($this->staff)])
        ->assertNotified();

    $settings = app(SettingsRepository::class);
    $audit = AuditLog::query()->where('event', 'settings.changed')->sole();

    expect($settings->get('registries', 'dynadot_api_key'))->toBe('DYNADOT-KEY-abcdef-123456')
        ->and($settings->get('registries', 'fi_epp_registrar_id'))->toBe('NN-REG-1')
        ->and(DB::table('settings')->pluck('value')->implode(' '))->not->toContain('DYNADOT-KEY-abcdef-123456')
        ->and($audit->context['keys'] ?? [])->toContain('dynadot_api_key', 'fi_epp_registrar_id')
        ->and((string) json_encode($audit->context))->not->toContain('DYNADOT-KEY-abcdef-123456');
});

it('never puts a stored secret into the page, and keeps it when the field is left empty', function () {
    app(SettingsRepository::class)->set('payments', 'paypal_client_secret', 'PAYPAL-SECRET-XYZ-987654', $this->staff, secret: true);

    $this->get('/admin/settings/payments')
        ->assertOk()
        ->assertDontSee('PAYPAL-SECRET-XYZ-987654')
        ->assertSee('…7654');

    Livewire::test(ManagePaymentSettings::class)
        ->assertFormSet(['paypal_client_secret' => null])
        ->fillForm(['paypal_client_id' => 'client-123'])
        ->callAction('save', data: ['code' => settingsCode($this->staff)]);

    expect(app(SettingsRepository::class)->get('payments', 'paypal_client_secret'))->toBe('PAYPAL-SECRET-XYZ-987654')
        ->and(app(SettingsRepository::class)->get('payments', 'paypal_client_id'))->toBe('client-123');
});

it('asks for explicit confirmation before switching a sandbox to live', function () {
    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['dynadot_sandbox' => false])
        ->callAction('save', data: ['code' => settingsCode($this->staff)])
        ->assertNotified();

    expect(app(SettingsRepository::class)->get('registries', 'dynadot_sandbox'))->toBeNull();

    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['dynadot_sandbox' => false])
        ->callAction('save', data: ['code' => settingsCode($this->staff, 1), 'confirm_live' => true]);

    expect(app(SettingsRepository::class)->get('registries', 'dynadot_sandbox'))->toBeFalse()
        ->and(AuditLog::query()->where('event', 'settings.changed')->sole()->context['switched_to_live'] ?? [])->toBe(['Use the Dynadot sandbox']);
});

it('neither stores nor sends the EPP password while the worker on node is offline', function () {
    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['fi_epp_password' => 'EPP-PASSWORD-123456'])
        ->callAction('save', data: ['code' => settingsCode($this->staff)])
        ->assertNotified();

    expect(Setting::query()->where('key', 'fi_epp_password')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'settings.changed')->exists())->toBeFalse();
});

it('runs the configuration check', function () {
    Livewire::test(ManagePaymentSettings::class)
        ->callAction('testConnection')
        ->assertNotified();
});

it('removes a secret only with a valid code', function () {
    app(SettingsRepository::class)->set('payments', 'btcpay_api_key', 'BTCPAY-API-KEY-000111', $this->staff, secret: true);

    Livewire::test(ManagePaymentSettings::class)
        ->callAction('removeSecret', data: ['key' => 'btcpay_api_key', 'code' => '000000']);

    expect(app(SettingsRepository::class)->has('payments', 'btcpay_api_key'))->toBeTrue();

    Livewire::test(ManagePaymentSettings::class)
        ->callAction('removeSecret', data: ['key' => 'btcpay_api_key', 'code' => settingsCode($this->staff)]);

    expect(app(SettingsRepository::class)->has('payments', 'btcpay_api_key'))->toBeFalse()
        ->and(AuditLog::query()->where('event', 'settings.secret_removed')->exists())->toBeTrue();
});

it('stores only what was changed on the page, so one left open puts nothing back', function () {
    app(SettingsRepository::class)->set('backups', 'sftp_path', '/northname', $this->staff);
    $leftOpen = Livewire::test(ManageBackupSettings::class);
    app(SettingsRepository::class)->set('backups', 'sftp_path', 'northname', $this->staff);

    $leftOpen
        ->assertFormSet(['sftp_path' => '/northname'])
        ->fillForm(['sftp_host' => 'backup.example.net'])
        ->callAction('save', data: ['code' => settingsCode($this->staff)])
        ->assertFormSet(['sftp_path' => 'northname', 'sftp_host' => 'backup.example.net']);

    expect(app(SettingsRepository::class)->get('backups', 'sftp_path'))->toBe('northname')
        ->and(AuditLog::query()->where('event', 'settings.changed')->sole()->context['keys'] ?? [])->toBe(['sftp_host']);
});

it('shows what is wrong with a field before it asks for the authenticator code', function () {
    // The server builds an ssh command from these, and refuses the same things (infra/scripts/22-backups.sh).
    Livewire::test(ManageBackupSettings::class)
        ->fillForm(['target' => 'sftp', 'sftp_host' => '-oProxyCommand=x', 'sftp_username' => 'backup user', 'sftp_path' => 'north;name'])
        ->mountAction('save')
        ->assertActionNotMounted()
        ->assertHasFormErrors(['sftp_host', 'sftp_username', 'sftp_path']);

    expect(app(SettingsRepository::class)->has('backups', 'sftp_username'))->toBeFalse();
});

it('keeps several choices of one setting, also none of them, and where the shop’s own addresses go', function () {
    withServiceBox(false);
    $this->get('/admin/settings/forwarding')->assertForbidden();
    withServiceBox();
    $this->get('/admin/settings/forwarding')->assertOk()->assertSee('SURBL')->assertSee('Spamhaus');
    $settings = fn (): ForwardingSettings => app(ForwardingSettings::class);

    expect($settings()->spamLists())->toBe(['surbl', 'msbl', 'blocklistde']);

    Livewire::test(ManageForwardingSettings::class)
        ->assertFormSet(['spam_lists' => ['surbl', 'msbl', 'blocklistde'], 'addresses_per_domain' => 25])
        ->fillForm(['spam_lists' => ['spamhaus', 'surbl'], 'own_addresses' => "anna Anna@example.org\n\nInfo  anna@example.org, ben@example.org\n"])
        ->callAction('save', data: ['code' => settingsCode($this->staff)])
        ->assertHasNoFormErrors()
        ->assertFormSet(['spam_lists' => ['surbl', 'spamhaus']]);

    expect($settings()->spamLists())->toBe(['surbl', 'spamhaus'])
        ->and($settings()->ownAddresses())->toBe(['anna' => ['anna@example.org'], 'info' => ['anna@example.org', 'ben@example.org']])
        ->and(AuditLog::query()->where('event', 'settings.changed')->sole()->context['keys'] ?? [])->toBe(['spam_lists', 'own_addresses']);

    Livewire::test(ManageForwardingSettings::class)->fillForm(['spam_lists' => []])->callAction('save', data: ['code' => settingsCode($this->staff, 1)]);
    expect($settings()->spamLists())->toBe([]);

    Livewire::test(ManageForwardingSettings::class)
        ->fillForm(['own_addresses' => 'anna: anna@example.org', 'messages_total' => 0])
        ->mountAction('save')
        ->assertActionNotMounted()
        ->assertHasFormErrors(['own_addresses', 'messages_total']);

    // Without a mail server of its own there is nothing to try here.
    Livewire::test(ManageForwardingSettings::class)->callAction('testConnection')->assertNotified();
});

it('only enables backups after the recovery kit has been shown and confirmed', function () {
    // The kit shows the repository password, so a first save with the switch on must keep everything but the switch.
    Livewire::test(ManageBackupSettings::class)
        ->fillForm([
            'enabled' => true,
            'target' => 'sftp',
            'sftp_host' => 'backup.example.net',
            'sftp_username' => 'northname-backups@example.net',
            'sftp_path' => 'northname',
            'sftp_host_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleExampleExampleExample',
            'restic_password' => 'RESTIC-PASSWORD-445566',
        ])
        ->callAction('save', data: ['code' => settingsCode($this->staff)])
        ->assertHasNoFormErrors()
        ->assertNotified('Backups stay off until the recovery kit is saved offline')
        ->assertFormSet(['enabled' => false, 'sftp_host' => 'backup.example.net']);

    expect(app(BackupSettings::class)->enabled())->toBeFalse()
        ->and(app(BackupSettings::class)->resticPassword())->toBe('RESTIC-PASSWORD-445566')
        ->and(app(BackupSettings::class)->storageLocation())->toBe('sftp://northname-backups@example.net@backup.example.net:22/northname');

    // The kit's location has to work in restic as it stands, and there a folder at the top of the disk takes two slashes.
    app(SettingsRepository::class)->set('backups', 'sftp_path', '/srv/northname', $this->staff);

    expect(app(BackupSettings::class)->storageLocation())->toBe('sftp://northname-backups@example.net@backup.example.net:22//srv/northname');

    Livewire::test(ManageBackupSettings::class)->callAction('confirmRecoveryKit');

    expect(app(BackupSettings::class)->recoveryKitConfirmedAt())->toBeNull();

    Livewire::test(ManageBackupSettings::class)
        ->callAction('showRecoveryKit', data: ['code' => settingsCode($this->staff, 1)])
        ->assertNotified();

    Livewire::test(ManageBackupSettings::class)->callAction('confirmRecoveryKit');

    expect(app(BackupSettings::class)->recoveryKitConfirmedAt())->not->toBeNull()
        ->and(AuditLog::query()->where('event', 'settings.recovery_kit_viewed')->exists())->toBeTrue();

    Livewire::test(ManageBackupSettings::class)
        ->fillForm(['enabled' => true])
        ->callAction('save', data: ['code' => settingsCode($this->staff, 2)]);

    expect(app(SettingsRepository::class)->get('backups', 'enabled'))->toBeTrue();
});
