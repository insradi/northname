<?php

use App\Backups\BackupProblem;
use App\Backups\Backups;
use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use App\Enums\StaffRole;
use App\Filament\Pages\Settings\ManageBackupSettings;
use App\Filament\Resources\BackupRuns\Pages\ListBackupRuns;
use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Models\User;
use App\Settings\Groups\BackupSettings;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * P04: off-site backups. The app decides what the root timer on server does (backup:next-task), gives it restic's
 * settings for that one run (backup:restic-env) and records how it went (backup:report).
 */

/**
 * Settings → Backups filled in (S3 unless overridden), with the recovery kit confirmed.
 *
 * @param  array<string, mixed>  $overrides
 */
function backupSettings(array $overrides = [], bool $enabled = true): void
{
    $values = array_merge([
        'target' => 's3',
        's3_endpoint' => 'https://s3.example.net/',
        's3_region' => 'eu-central-1',
        's3_bucket' => 'northname-backups',
        's3_access_key' => 'ACCESS-KEY-123',
        's3_secret_key' => 'SECRET-KEY-456',
        'restic_password' => 'REPOSITORY-PASSWORD-789',
        BackupSettings::RECOVERY_KIT_CONFIRMED_AT => '2026-09-30T10:00:00+00:00',
        'schedule_time' => '03:30',
        'retention_days' => 45,
        'enabled' => $enabled,
    ], $overrides);

    foreach ($values as $key => $value) {
        app(SettingsRepository::class)->set('backups', $key, $value, null);
    }
}

function finishRun(?BackupRun $run, bool $succeeded = true): BackupRun
{
    expect($run)->not->toBeNull();
    app(Backups::class)->report($run, $succeeded, $succeeded ? ['snapshot' => str_repeat('ab', 32), 'bytes' => 52_428_800] : ['error' => 'Fatal: unable to open repository']);

    return $run->refresh();
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-01 03:00', 'UTC'));
});

it('hands the server the day’s backup when its time has come, once a day, then the first restore check', function () {
    backupSettings();
    $backups = app(Backups::class);

    // Switched on before today's 03:30: yesterday's backup is missing, so one starts at once.
    $first = $backups->nextTask();
    expect($first?->kind)->toBe(BackupKind::Backup)
        ->and($first?->status)->toBe(BackupRunStatus::Running)
        ->and($first?->trigger)->toBe(BackupRun::SCHEDULE);

    expect($backups->nextTask())->toBeNull();
    finishRun($first);

    // After the first good backup, its restore is checked.
    $this->travel(5)->minutes();
    $check = $backups->nextTask();
    expect($check?->kind)->toBe(BackupKind::RestoreCheck);
    finishRun($check);

    $this->travel(5)->minutes();
    expect($backups->nextTask())->toBeNull();

    // Today's slot.
    $this->travelTo(CarbonImmutable::parse('2026-10-01 03:30', 'UTC'));
    $second = $backups->nextTask();
    expect($second?->kind)->toBe(BackupKind::Backup);
    finishRun($second);

    $this->travel(5)->minutes();
    expect($backups->nextTask())->toBeNull()
        ->and(BackupRun::query()->count())->toBe(3);
});

it('checks the restore again after the next good backup when the last check failed, and monthly otherwise', function () {
    backupSettings();
    $backups = app(Backups::class);

    finishRun($backups->nextTask());
    $this->travel(5)->minutes();
    finishRun($backups->nextTask(), succeeded: false);

    $this->travel(5)->minutes();
    expect($backups->nextTask())->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-10-01 03:30', 'UTC'));
    finishRun($backups->nextTask());
    $this->travel(5)->minutes();
    $retry = $backups->nextTask();
    expect($retry?->kind)->toBe(BackupKind::RestoreCheck);
    finishRun($retry);

    // A month later, after that day's backup.
    $this->travelTo(CarbonImmutable::parse('2026-11-01 03:30', 'UTC'));
    finishRun($backups->nextTask());
    $this->travel(5)->minutes();
    expect($backups->nextTask()?->kind)->toBe(BackupKind::RestoreCheck);
});

it('gives nothing to do while backups are off, and staff can still ask for a run', function () {
    backupSettings(enabled: false);
    $owner = User::factory()->staff()->create();

    expect(app(Backups::class)->nextTask())->toBeNull();

    $run = app(Backups::class)->request(BackupKind::Backup, $owner);

    expect(app(Backups::class)->nextTask()?->is($run))->toBeTrue()
        ->and(AuditLog::query()->where('event', 'backup.requested')->sole()->user_id)->toBe($owner->id);
});

it('counts a run the server never reported back on as failed, so the next can start', function () {
    backupSettings();
    $stuck = app(Backups::class)->nextTask();

    $this->travel(2)->hours();
    expect(app(Backups::class)->nextTask())->toBeNull()
        ->and($stuck?->refresh()->status)->toBe(BackupRunStatus::Running);

    $this->travel(61)->minutes();
    $next = app(Backups::class)->nextTask();

    expect($stuck?->refresh()->status)->toBe(BackupRunStatus::Failed)
        ->and($stuck?->error)->toContain('never reported back')
        ->and($next?->kind)->toBe(BackupKind::Backup);
});

it('refuses runs until the storage and the recovery kit are there, and twice the same kind', function () {
    $owner = User::factory()->staff()->create();
    $backups = app(Backups::class);

    expect(fn () => $backups->request(BackupKind::StorageTest, $owner))->toThrow(BackupProblem::class, 'S3 bucket is missing');

    backupSettings([BackupSettings::RECOVERY_KIT_CONFIRMED_AT => null], enabled: false);

    // Testing the storage needs no recovery kit; backing up does.
    expect($backups->request(BackupKind::StorageTest, $owner)->kind)->toBe(BackupKind::StorageTest)
        ->and(fn () => $backups->request(BackupKind::Backup, $owner))->toThrow(BackupProblem::class, 'recovery kit')
        ->and(fn () => $backups->request(BackupKind::StorageTest, $owner))->toThrow(BackupProblem::class, 'waiting for the server');
});

it('leaves the server to production once production runs the app', function () {
    backupSettings();
    config(['northname.server.production_artisan' => base_path('artisan')]);

    expect(app(Backups::class)->nextTask())->toBeNull()
        ->and(fn () => app(Backups::class)->request(BackupKind::Backup, User::factory()->staff()->create()))->toThrow(BackupProblem::class, 'run by production');
});

it('gives restic its settings only for a run in progress, without line breaks', function () {
    backupSettings();
    $backups = app(Backups::class);
    $run = BackupRun::query()->create(['kind' => BackupKind::Backup, 'status' => BackupRunStatus::Requested, 'trigger' => BackupRun::SCHEDULE]);

    expect(fn () => $backups->resticEnvironment($run))->toThrow(BackupProblem::class);

    $run->update(['status' => BackupRunStatus::Running]);

    expect($backups->resticEnvironment($run))->toBe([
        'RESTIC_PASSWORD' => 'REPOSITORY-PASSWORD-789',
        'NN_KEEP_DAYS' => '45',
        'RESTIC_REPOSITORY' => 's3:https://s3.example.net/northname-backups',
        'AWS_ACCESS_KEY_ID' => 'ACCESS-KEY-123',
        'AWS_SECRET_ACCESS_KEY' => 'SECRET-KEY-456',
        'AWS_DEFAULT_REGION' => 'eu-central-1',
    ]);

    backupSettings([
        'target' => 'sftp',
        'sftp_host' => 'backup.example.org',
        'sftp_port' => 23,
        'sftp_username' => 'u12345',
        'sftp_path' => 'northname',
        'sftp_host_key' => 'backup.example.org ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleHostKey comment',
    ]);

    // SFTP needs the server's own key first (22-backups.sh registers it).
    expect(fn () => $backups->resticEnvironment($run))->toThrow(BackupProblem::class, 'SFTP key');

    $this->artisan('backup:sftp-key', ['key' => 'not a key'])->assertFailed();
    $this->artisan('backup:sftp-key', ['key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIServerKey northname-backup@server.northname.example'])->assertSuccessful();

    expect($backups->resticEnvironment($run))->toMatchArray([
        'NN_SFTP_HOST' => 'backup.example.org',
        'NN_SFTP_PORT' => '23',
        'NN_SFTP_USER' => 'u12345',
        'NN_SFTP_PATH' => 'northname',
        'NN_SFTP_HOST_KEY' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleHostKey',
    ])->not->toHaveKey('RESTIC_REPOSITORY');

    backupSettings(['restic_password' => "two\nlines"]);

    expect(fn () => $backups->resticEnvironment($run))->toThrow(BackupProblem::class, 'RESTIC_PASSWORD');
});

it('talks to the root timer through its three commands', function () {
    backupSettings();

    $this->artisan('backup:next-task')->expectsOutputToContain(' backup')->assertSuccessful();
    $run = BackupRun::query()->sole();

    $this->artisan('backup:restic-env', ['run' => $run->id])
        ->expectsOutputToContain('RESTIC_PASSWORD=REPOSITORY-PASSWORD-789')
        ->expectsOutputToContain('RESTIC_REPOSITORY=s3:https://s3.example.net/northname-backups')
        ->assertSuccessful();

    $this->artisan('backup:report', ['run' => $run->id, 'outcome' => 'succeeded', '--snapshot' => 'abc123', '--bytes' => '1048576', '--files' => '42', '--seconds' => '75', '--details' => '{"databases":3,"added_bytes":2048}'])
        ->assertSuccessful();

    $run->refresh();

    expect($run->status)->toBe(BackupRunStatus::Succeeded)
        ->and($run->snapshot)->toBe('abc123')
        ->and($run->bytes)->toBe(1_048_576)
        ->and($run->details)->toBe(['databases' => 3, 'added_bytes' => 2048])
        ->and(AuditLog::query()->where('event', 'backup.succeeded')->exists())->toBeTrue();

    // Only once, and only for a running run.
    $this->artisan('backup:report', ['run' => $run->id, 'outcome' => 'failed'])->assertFailed();
    $this->artisan('backup:restic-env', ['run' => $run->id])->assertFailed();
    $this->artisan('backup:next-task')->expectsOutputToContain('restore_check')->assertSuccessful();
});

it('lets owners ask for runs in the admin and test the storage from the settings page', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    backupSettings(enabled: false);
    $owner = User::factory()->staff()->withAppAuthentication()->create(['name' => 'Kaisa']);
    $this->actingAs($owner);

    BackupRun::query()->create([
        'kind' => BackupKind::RestoreCheck, 'status' => BackupRunStatus::Succeeded, 'trigger' => BackupRun::SCHEDULE,
        'started_at' => now()->subMinutes(3), 'finished_at' => now(), 'seconds' => 180, 'details' => ['tables' => 212, 'commits' => 260],
    ]);

    Livewire::test(ListBackupRuns::class)
        ->assertSee('Switched off')
        ->assertSee('s3.example.net/northname-backups')
        ->assertSee('tables: 212, commits: 260')
        ->callAction('backUpNow')
        ->assertNotified('Asked: the server starts within five minutes.')
        ->callAction('backUpNow')
        ->assertNotified('Not asked');

    Livewire::test(ManageBackupSettings::class)->callAction('testConnection')->assertNotified('Storage test asked for');

    expect(BackupRun::query()->where('status', BackupRunStatus::Requested->value)->pluck('kind')->map->value->sort()->values()->all())->toBe(['backup', 'storage_test'])
        ->and(BackupRun::query()->where('status', BackupRunStatus::Requested->value)->pluck('requested_by')->unique()->all())->toBe([$owner->id]);

    $this->get('/admin/backups')->assertOk()->assertSee('Kaisa');

    $this->actingAs(User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create());

    Livewire::test(ListBackupRuns::class)
        ->assertActionHidden('backUpNow')
        ->assertActionHidden('checkRestoreNow')
        ->assertActionHidden('testBackupStorage');
});
