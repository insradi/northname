<?php

namespace App\Console\Commands;

use App\Backups\Backups;
use App\Models\BackupRun;
use App\Settings\Groups\BackupSettings;
use App\Support\ServerRole;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Where the off-site backups stand, as "name: value" lines that ./northname reads and a person can too. No secrets.
 */
class BackupStatus extends Command
{
    protected $signature = 'backup:status {run? : Only this run}';

    protected $description = 'Where the off-site backups stand: storage, recovery kit, switch and the last run';

    public function handle(BackupSettings $settings, Backups $backups): int
    {
        $run = $this->argument('run') === null
            ? BackupRun::query()->latest('id')->first()
            : BackupRun::query()->find((int) $this->argument('run'));

        $lines = [
            'environment' => ServerRole::owner(),
            'storage' => $backups->problems(false) === [] ? (string) $settings->storageLocation() : 'not set up',
            'missing' => implode(' ', $backups->problems()) ?: 'nothing',
            'recovery kit' => $settings->recoveryKitConfirmedAt() === null ? 'not confirmed' : 'confirmed',
            'switched' => $settings->enabled() ? 'on' : 'off',
            'last run' => $run === null ? 'none' : $run->id.' '.$run->kind->value.' '.$run->status->value,
        ];

        if ($run !== null && $run->error !== null) {
            $lines['error'] = Str::squish($run->error);
        }

        foreach ($lines as $name => $value) {
            $this->line($name.': '.$value);
        }

        return self::SUCCESS;
    }
}
