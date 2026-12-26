<?php

namespace App\Backups;

use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use App\Models\User;
use App\Settings\Groups\BackupSettings;
use App\Support\Audit;
use App\Support\ServerRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Off-site backups (P04): the app decides, root on the server does the work. Every five minutes the root timer
 * (infra/scripts/22-backups.sh) asks `backup:next-task` what to do: a run staff asked for, the day's backup once its
 * time has come, or the monthly restore check after a good backup. It takes the restic settings from
 * `backup:restic-env`, collects what exists only on the server, sends it encrypted with restic, and reports the
 * outcome to `backup:report`. Only the environment that owns the server (App\Support\ServerRole) hands out work.
 */
class Backups
{
    public function __construct(private readonly BackupSettings $settings) {}

    /**
     * The next piece of work for the server, marked running; null when there is none.
     */
    public function nextTask(?CarbonInterface $now = null): ?BackupRun
    {
        if (! ServerRole::ownsServer()) {
            return null;
        }

        $now = CarbonImmutable::instance($now ?? now());

        return DB::transaction(function () use ($now): ?BackupRun {
            $this->closeStuck($now);

            $run = BackupRun::query()->where('status', BackupRunStatus::Requested->value)->orderBy('id')->lockForUpdate()->first()
                ?? $this->scheduled($now);

            $run?->update(['status' => BackupRunStatus::Running, 'started_at' => $now]);

            return $run;
        });
    }

    /**
     * Staff ask for a run now; the server takes it within five minutes. A backup or a restore check needs the storage
     * set up and the recovery kit confirmed, as switching backups on does (P16); a storage test only the storage.
     * Nobody is named when it comes from `backup:configure` (./northname).
     *
     * @throws BackupProblem
     */
    public function request(BackupKind $kind, ?User $staff): BackupRun
    {
        if (! ServerRole::ownsServer()) {
            throw new BackupProblem('The server’s backups are run by '.ServerRole::owner().' now: ask there.');
        }

        $problems = $this->problems($kind !== BackupKind::StorageTest);

        if ($problems !== []) {
            throw new BackupProblem(implode(' ', $problems));
        }

        if (BackupRun::query()->where('kind', $kind->value)->whereIn('status', [BackupRunStatus::Requested->value, BackupRunStatus::Running->value])->exists()) {
            throw new BackupProblem('One is waiting for the server or running already.');
        }

        $run = BackupRun::create([
            'kind' => $kind,
            'status' => BackupRunStatus::Requested,
            'trigger' => BackupRun::STAFF,
            'requested_by' => $staff?->id,
        ]);

        Audit::record('backup.requested', $staff, ['backup_run' => $run->id, 'kind' => $kind->value]);

        return $run;
    }

    /**
     * What stands between the server and the storage (and, for backups, the recovery kit P16 asks for).
     *
     * @return list<string>
     */
    public function problems(bool $forBackups = true): array
    {
        $problems = array_map(fn (string $label): string => "Settings → Backups: {$label} is missing.", $this->settings->missingStorage());

        if ($forBackups && $this->settings->recoveryKitConfirmedAt() === null) {
            $problems[] = 'The recovery kit hasn’t been confirmed as saved offline (Settings → Backups).';
        }

        return $problems;
    }

    /**
     * What restic needs for the run the server is doing now. These are secrets, so only for a run marked running, and
     * only for `backup:restic-env` to pipe into the root script, never to a log. Line breaks are refused: one value
     * per line is the format.
     *
     * @return array<string, string>
     *
     * @throws BackupProblem
     */
    public function resticEnvironment(BackupRun $run): array
    {
        if ($run->status !== BackupRunStatus::Running) {
            throw new BackupProblem('That run isn’t running.');
        }

        if ($this->settings->missingStorage() !== []) {
            throw new BackupProblem(implode(' ', $this->problems(false)));
        }

        $environment = [
            'RESTIC_PASSWORD' => $this->settings->resticPassword(),
            'NN_KEEP_DAYS' => (string) $this->settings->retentionDays(),
        ];

        if ($this->settings->target() === 'sftp') {
            $environment += [
                'NN_SFTP_HOST' => $this->settings->sftpHost(),
                'NN_SFTP_PORT' => (string) $this->settings->sftpPort(),
                'NN_SFTP_USER' => $this->settings->sftpUsername(),
                'NN_SFTP_PATH' => $this->settings->sftpPath(),
                'NN_SFTP_HOST_KEY' => $this->settings->sftpHostKey(),
            ];
        } else {
            $environment += [
                'RESTIC_REPOSITORY' => 's3:'.$this->settings->s3Endpoint().'/'.$this->settings->s3Bucket(),
                'AWS_ACCESS_KEY_ID' => $this->settings->s3AccessKey(),
                'AWS_SECRET_ACCESS_KEY' => $this->settings->s3SecretKey(),
            ];

            $region = $this->settings->s3Region();

            if ($region !== null) {
                $environment['AWS_DEFAULT_REGION'] = $region;
            }
        }

        foreach ($environment as $key => $value) {
            if (preg_match('/[\r\n\0]/', $value) === 1) {
                throw new BackupProblem("The setting behind {$key} has a line break in it.");
            }
        }

        return $environment;
    }

    /**
     * What the server reports when a run ends. A failure reaches staff through monitoring (App\Monitoring).
     *
     * @param  array{snapshot?: ?string, bytes?: ?int, files?: ?int, seconds?: ?int, details?: ?array<array-key, mixed>, error?: ?string}  $facts
     */
    public function report(BackupRun $run, bool $succeeded, array $facts = []): void
    {
        $run->update([
            'status' => $succeeded ? BackupRunStatus::Succeeded : BackupRunStatus::Failed,
            'finished_at' => now(),
            'snapshot' => $facts['snapshot'] ?? null,
            'bytes' => $facts['bytes'] ?? null,
            'files' => $facts['files'] ?? null,
            'seconds' => $facts['seconds'] ?? null,
            'details' => $facts['details'] ?? null,
            'error' => $succeeded ? null : Str::limit(trim((string) ($facts['error'] ?? '')) ?: 'The server gave no reason.', 2000),
        ]);

        Audit::record($succeeded ? 'backup.succeeded' : 'backup.failed', null, ['backup_run' => $run->id, 'kind' => $run->kind->value]);
    }

    /**
     * A run the server took and never reported back on (systemd stops the job after three hours, a reboot ends it)
     * counts as failed, so the next one can start and monitoring says what happened.
     */
    private function closeStuck(CarbonImmutable $now): void
    {
        $hours = config()->integer('northname.backups.stuck_after_hours');
        $stuck = BackupRun::query()
            ->where('status', BackupRunStatus::Running->value)
            ->where('started_at', '<=', $now->subHours($hours))
            ->lockForUpdate()
            ->get();

        foreach ($stuck as $run) {
            $this->report($run, false, ['error' => "The server never reported back within {$hours} hours: the job was stopped or the server restarted (journalctl -u northname-backup)."]);
        }
    }

    /**
     * The day's backup once its time has come (one a day, a missed one caught up at once), then the restore check
     * when the last one is old enough and a backup has succeeded since.
     */
    private function scheduled(CarbonImmutable $now): ?BackupRun
    {
        if (! $this->settings->enabled() || $this->problems() !== []) {
            return null;
        }

        $stuck = $now->subHours(config()->integer('northname.backups.stuck_after_hours'));

        if (BackupRun::query()->where('status', BackupRunStatus::Running->value)->where('started_at', '>', $stuck)->exists()) {
            return null;
        }

        $due = $now->setTimeFromTimeString($this->settings->scheduleTime());

        if ($due->greaterThan($now)) {
            $due = $due->subDay();
        }

        $backedUp = BackupRun::query()
            ->where('kind', BackupKind::Backup->value)
            ->where('trigger', BackupRun::SCHEDULE)
            ->where('created_at', '>=', $due)
            ->exists();

        if (! $backedUp) {
            return BackupRun::create(['kind' => BackupKind::Backup, 'status' => BackupRunStatus::Requested, 'trigger' => BackupRun::SCHEDULE]);
        }

        $lastBackup = BackupRun::query()->where('kind', BackupKind::Backup->value)->where('status', BackupRunStatus::Succeeded->value)->latest('finished_at')->first();
        $lastCheck = BackupRun::query()->where('kind', BackupKind::RestoreCheck->value)->latest('id')->first();

        // A failed check is tried again on the next good backup, a good one when it is old enough.
        if ($lastBackup !== null && ($lastCheck === null
            || ($lastCheck->created_at->lessThan($lastBackup->finished_at ?? $now)
                && ($lastCheck->status === BackupRunStatus::Failed
                    || $lastCheck->created_at->lessThan($now->subDays(config()->integer('northname.backups.restore_check_days'))))))) {
            return BackupRun::create(['kind' => BackupKind::RestoreCheck, 'status' => BackupRunStatus::Requested, 'trigger' => BackupRun::SCHEDULE]);
        }

        return null;
    }
}
