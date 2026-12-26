<?php

namespace App\Monitoring\Checks;

use App\Backups\Backups;
use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Settings\Groups\BackupSettings;
use App\Settings\SettingsRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * Off-site backups (P04): switched on, taken by the server, recent, and restorable. Production without backups is a
 * failure; staging without them only a warning.
 */
class BackupFreshness extends BaseCheck
{
    public function __construct(
        private readonly BackupSettings $settings,
        private readonly Backups $backups,
        private readonly SettingsRepository $repository,
    ) {}

    public function key(): string
    {
        return 'backups';
    }

    public function label(): string
    {
        return 'Off-site backups';
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function run(): CheckResult
    {
        if (! $this->settings->enabled()) {
            return app()->isProduction()
                ? CheckResult::failing('Backups are switched off in production (Settings → Backups): nothing is copied off the server.')
                : CheckResult::warning('Backups are switched off (Settings → Backups).');
        }

        $now = now();
        $stuck = BackupRun::query()
            ->where('status', BackupRunStatus::Running->value)
            ->where('started_at', '<=', $now->copy()->subHours(config()->integer('northname.backups.stuck_after_hours')))
            ->oldest('started_at')
            ->first();

        if ($stuck !== null) {
            return CheckResult::failing("A {$this->kind($stuck)} started at {$this->time($stuck->started_at)} and never reported back: the backup job on server may have died (journalctl -u northname-backup).");
        }

        $unclaimed = BackupRun::query()
            ->where('status', BackupRunStatus::Requested->value)
            ->where('created_at', '<=', $now->copy()->subMinutes(config()->integer('northname.backups.unclaimed_after_minutes')))
            ->oldest('id')
            ->first();

        if ($unclaimed !== null) {
            return CheckResult::failing("A {$this->kind($unclaimed)} has waited for the server since {$this->time($unclaimed->created_at)}: is northname-backup.timer running?");
        }

        $problems = $this->backups->problems();

        if ($problems !== []) {
            return CheckResult::failing('Backups are switched on but can’t run. '.implode(' ', $problems));
        }

        $last = $this->latestFinished(BackupKind::Backup);

        if ($last !== null && $last->status === BackupRunStatus::Failed) {
            return CheckResult::failing("The last backup, at {$this->time($last->finished_at)}, failed: ".Str::limit((string) $last->error, 300));
        }

        $good = $this->latestFinished(BackupKind::Backup, BackupRunStatus::Succeeded);
        $maxAge = config()->integer('northname.backups.max_age_hours');

        if ($good === null) {
            $enabledAt = $this->repository->meta(BackupSettings::key(), 'enabled')['updated_at'] ?? null;

            if ($enabledAt === null) {
                return CheckResult::unknown('No backup has succeeded yet, and when backups were switched on isn’t recorded.');
            }

            return $enabledAt->diffInHours($now, true) >= $maxAge
                ? CheckResult::failing("No backup has succeeded since backups were switched on, {$this->time($enabledAt)}.")
                : CheckResult::warning("Waiting for the first backup (daily at {$this->settings->scheduleTime()} UTC, or Back up now).");
        }

        $backedUpAt = $good->finished_at;

        if ($backedUpAt === null || $backedUpAt->diffInHours($now, true) >= $maxAge) {
            return CheckResult::failing("The last good backup is from {$this->time($backedUpAt)}, more than {$maxAge} hours ago.");
        }

        $summary = "Last backup {$this->time($backedUpAt)}"
            .($good->bytes === null ? '' : ', '.Number::fileSize($good->bytes, maxPrecision: 1))
            .($good->snapshot === null ? '' : ', snapshot '.Str::limit($good->snapshot, 8, '')).'.';
        $check = $this->latestFinished(BackupKind::RestoreCheck);

        if ($check !== null && $check->status === BackupRunStatus::Failed) {
            return CheckResult::failing("The last restore check, at {$this->time($check->finished_at)}, failed: ".Str::limit((string) $check->error, 300));
        }

        $checkDays = config()->integer('northname.backups.restore_check_days');

        if ($check === null) {
            return $backedUpAt->diffInDays($now, true) >= 1
                ? CheckResult::warning($summary.' No restore check has been made yet.')
                : CheckResult::ok($summary.' The first restore check follows.');
        }

        $checkedAt = $check->finished_at;

        if ($checkedAt === null || $checkedAt->diffInDays($now, true) >= $checkDays + 2) {
            return CheckResult::warning($summary." The last restore check is from {$this->time($checkedAt)}, more than {$checkDays} days ago.");
        }

        return CheckResult::ok($summary." Restore checked {$this->time($checkedAt)}.");
    }

    private function latestFinished(BackupKind $kind, ?BackupRunStatus $status = null): ?BackupRun
    {
        return BackupRun::query()
            ->where('kind', $kind->value)
            ->whereIn('status', $status === null ? [BackupRunStatus::Succeeded->value, BackupRunStatus::Failed->value] : [$status->value])
            ->latest('finished_at')
            ->latest('id')
            ->first();
    }

    private function kind(BackupRun $run): string
    {
        return mb_strtolower($run->kind->getLabel());
    }

    private function time(?CarbonInterface $at): string
    {
        return $at === null ? 'an unknown time' : $at->copy()->utc()->format('Y-m-d H:i').' UTC';
    }
}
