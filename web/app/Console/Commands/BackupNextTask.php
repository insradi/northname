<?php

namespace App\Console\Commands;

use App\Backups\Backups;
use Illuminate\Console\Command;

/**
 * For the root backup timer on server (P04): the next run to do, as "<id> <kind>", or "none". The run is marked running.
 */
class BackupNextTask extends Command
{
    protected $signature = 'backup:next-task';

    protected $description = 'For the root backup timer: the next backup run to do ("<id> <kind>"), or "none"';

    public function handle(Backups $backups): int
    {
        $run = $backups->nextTask();

        $this->line($run === null ? 'none' : $run->id.' '.$run->kind->value);

        return self::SUCCESS;
    }
}
