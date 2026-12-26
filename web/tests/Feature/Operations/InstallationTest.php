<?php

use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Models\Setting;
use App\Settings\Groups\BackupSettings;
use App\Settings\SettingsRepository;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/*
 * P59: what ./northname needs from the app when Northname is installed on other servers: the addresses it reads
 * from the host, a check that database and APP_KEY belong together, and the backup storage entered during setup.
 */

/**
 * The config as it would be with this hosts.conf on the server.
 *
 * @return array<string, mixed>
 */
function configWithHosts(string $contents): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'nn-hosts');
    file_put_contents($file, $contents);
    $before = $_ENV['NORTHNAME_HOSTS_FILE'] ?? null;
    $_ENV['NORTHNAME_HOSTS_FILE'] = $_SERVER['NORTHNAME_HOSTS_FILE'] = $file;

    try {
        return require config_path('northname.php');
    } finally {
        $_ENV['NORTHNAME_HOSTS_FILE'] = $_SERVER['NORTHNAME_HOSTS_FILE'] = $before;
        unlink($file);
    }
}

it('takes the shop and every address from the hosts file, wherever the servers are', function () {
    $config = configWithHosts("# comment (with; anything) in it\nSHOP_NAME='Two Words & Co'\nSHOP_DOMAIN='Shop.Example'\nSHOP_COUNTRY='se'\nSERVER_V4=198.51.100.1\nSERVER_V6=2001:db8:1::1\nSERVER_SPARE_V4=203.0.113.9\nNS1_V4=198.51.100.2\nNS1_V6=2001:db8:2::1\nNS2_V4=203.0.113.3\nNS2_V6=\nROLE=server\n");

    expect($config['shop'])->toBe(['name' => 'Two Words & Co', 'domain' => 'shop.example', 'country' => 'SE'])
        ->and($config['server']['address'])->toBe('198.51.100.1')
        ->and($config['dns']['nameserver_addresses'])->toBe(['198.51.100.2', '203.0.113.3'])
        ->and($config['monitoring']['websites']['https://shop.example/up'])->toBe(['198.51.100.1', '2001:db8:1::1'])
        ->and($config['monitoring']['nameservers'])->toBe([
            'ns1.shop.example' => ['198.51.100.2', '2001:db8:2::1'],
            // No IPv6 at that provider: nothing to ask there.
            'ns2.shop.example' => ['203.0.113.3'],
        ]);
});

it('does without a hosts file, and never invents an address or somebody else’s domain', function () {
    $config = configWithHosts('');

    expect($config['server']['address'])->toBeNull()
        ->and($config['dns']['nameserver_addresses'])->toBe([])
        ->and($config['monitoring']['nameservers'])->toBe(['ns1.localhost' => []]);
});

it('notices a database restored next to another APP_KEY, by name only', function () {
    app(SettingsRepository::class)->set('email', 'smtp_host', 'smtp.example.net', null);
    $this->artisan('settings:check')->expectsOutputToContain('1 saved settings open with this APP_KEY')->assertSuccessful();

    $other = new Encrypter(random_bytes(32), 'AES-256-CBC');
    DB::table('settings')->insert(['group' => 'registries', 'key' => 'dynadot_api_key', 'value' => $other->encrypt('KEY-FROM-ELSEWHERE'), 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('settings:check')
        ->expectsOutputToContain('1 of 2 saved settings don’t open with this APP_KEY: registries.dynadot_api_key')
        ->doesntExpectOutputToContain('KEY-FROM-ELSEWHERE')
        ->assertFailed();
});

it('saves the backup storage entered during setup, asks for a test of it, and leaves the switch alone', function () {
    $file = (string) tempnam(sys_get_temp_dir(), 'nn-storage');
    $answers = fn (string $lines) => file_put_contents($file, "\u{FEFF}".str_replace("\n", "\r\n", $lines));

    $answers("TARGET=s3\nS3_ENDPOINT=not a url\nS3_BUCKET=northname\n");
    $this->artisan('backup:configure', ['--from' => $file])->assertFailed();
    expect(Setting::query()->count())->toBe(0);

    $answers("TARGET=s3\nS3_ENDPOINT=https://s3.eu-north-1.amazonaws.com\nS3_REGION=eu-north-1\nS3_BUCKET=northname\nS3_ACCESS_KEY=AKIA123\nS3_SECRET_KEY=abc/def+ghi=\nRESTIC_PASSWORD=a password = with signs\nENABLED=1\nRECOVERY_KIT_CONFIRMED_AT=2026-12-22\n");
    $this->artisan('backup:configure', ['--from' => $file])
        ->expectsOutputToContain('storage test asked for')
        ->doesntExpectOutputToContain('abc/def')
        ->assertSuccessful();
    unlink($file);

    $settings = app(BackupSettings::class);
    $run = BackupRun::query()->sole();

    expect($settings->s3SecretKey())->toBe('abc/def+ghi=')
        ->and($settings->resticPassword())->toBe('a password = with signs')
        ->and($settings->missingStorage())->toBe([])
        // Neither can be set from the console.
        ->and($settings->enabled())->toBeFalse()
        ->and($settings->recoveryKitConfirmedAt())->toBeNull()
        ->and($run->kind)->toBe(BackupKind::StorageTest)
        ->and($run->requested_by)->toBeNull()
        ->and(json_encode(AuditLog::query()->where('event', 'settings.changed')->sole()->getAttribute('context')))->toContain('s3_secret_key')->not->toContain('abc/def');

    $run->update(['status' => BackupRunStatus::Failed, 'error' => "Fatal: unable to open\nrepository"]);

    $this->artisan('backup:status')
        ->expectsOutputToContain('storage: https://s3.eu-north-1.amazonaws.com/northname')
        ->expectsOutputToContain('recovery kit: not confirmed')
        ->expectsOutputToContain('switched: off')
        ->expectsOutputToContain("last run: {$run->id} storage_test failed")
        ->expectsOutputToContain('error: Fatal: unable to open repository')
        ->assertSuccessful();
});

it('forgets the region of the storage before it when the new one has none', function () {
    app(SettingsRepository::class)->set('backups', 's3_region', 'eu-north-1', null);
    $file = (string) tempnam(sys_get_temp_dir(), 'nn-storage');
    file_put_contents($file, "TARGET=s3\nS3_ENDPOINT=https://s3.example.net\nS3_REGION=-\nS3_BUCKET=northname\nS3_ACCESS_KEY=AKIA123\nS3_SECRET_KEY=abc\nRESTIC_PASSWORD=a password\n");

    $this->artisan('backup:configure', ['--from' => $file])->expectsOutputToContain('cleared: s3_region')->assertSuccessful();
    unlink($file);

    expect(app(BackupSettings::class)->s3Region())->toBeNull()
        ->and(app(BackupSettings::class)->missingStorage())->toBe([]);
});

it('tests the storage that came along with the data, without changing it', function () {
    $this->artisan('backup:configure', ['--test' => true])->expectsOutputToContain('is missing')->assertFailed();

    foreach (['target' => 's3', 's3_endpoint' => 'https://s3.example.net', 's3_bucket' => 'northname', 's3_access_key' => 'AKIA123', 's3_secret_key' => 'abc', 'restic_password' => 'a password'] as $key => $value) {
        app(SettingsRepository::class)->set('backups', $key, $value, null, secret: str_contains($key, 'secret') || str_contains($key, 'password'));
    }

    $before = Setting::query()->orderBy('id')->get()->toArray();
    $this->artisan('backup:configure', ['--test' => true])->expectsOutputToContain('storage test asked for')->assertSuccessful();

    expect(BackupRun::query()->sole()->kind)->toBe(BackupKind::StorageTest)
        ->and(Setting::query()->orderBy('id')->get()->toArray())->toBe($before)
        ->and(AuditLog::query()->where('event', 'settings.changed')->exists())->toBeFalse();
});
