<?php

namespace App\Console\Commands;

use App\Backups\Backups;
use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use Illuminate\Console\Command;

/**
 * For the root backup timer on server (P04): how a run ended.
 */
class BackupReport extends Command
{
    protected $signature = 'backup:report {run} {outcome : succeeded or failed}
        {--snapshot= : The restic snapshot ID} {--bytes=} {--files=} {--seconds=}
        {--details= : What a check found, as JSON} {--error= : What went wrong}';

    protected $description = 'For the root backup timer: record how a backup run ended';

    public function handle(Backups $backups): int
    {
        $run = BackupRun::query()->find((int) $this->argument('run'));
        $outcome = $this->argument('outcome');

        if ($run === null || $run->status !== BackupRunStatus::Running || ! in_array($outcome, ['succeeded', 'failed'], true)) {
            $this->error('That run isn’t running, or the outcome isn’t "succeeded" or "failed".');

            return self::FAILURE;
        }

        $details = $this->option('details');
        $details = is_string($details) && $details !== '' ? json_decode($details, true) : null;

        $backups->report($run, $outcome === 'succeeded', [
            'snapshot' => $this->text('snapshot'),
            'bytes' => $this->number('bytes'),
            'files' => $this->number('files'),
            'seconds' => $this->number('seconds'),
            'details' => is_array($details) ? $details : null,
            'error' => $this->text('error'),
        ]);

        $this->line('recorded');

        return self::SUCCESS;
    }

    private function text(string $option): ?string
    {
        $value = $this->option($option);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function number(string $option): ?int
    {
        $value = $this->option($option);

        return is_numeric($value) ? (int) $value : null;
    }
}
