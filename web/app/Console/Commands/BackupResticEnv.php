<?php

namespace App\Console\Commands;

use App\Backups\BackupProblem;
use App\Backups\Backups;
use App\Models\BackupRun;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * For the root backup timer on server only (P04): restic's settings for the run it is doing, as KEY=value lines on
 * standard output, which the root script reads into restic's environment. They are secrets: never run this by hand.
 */
class BackupResticEnv extends Command
{
    protected $signature = 'backup:restic-env {run : The run the server is doing}';

    protected $description = 'For the root backup timer only: restic settings of a running backup run (secrets; never run by hand)';

    public function handle(Backups $backups): int
    {
        $run = BackupRun::query()->find((int) $this->argument('run'));

        if ($run === null) {
            $this->error('No such run.');

            return self::FAILURE;
        }

        try {
            $environment = $backups->resticEnvironment($run);
        } catch (BackupProblem $problem) {
            $this->error($problem->getMessage());

            return self::FAILURE;
        }

        foreach ($environment as $key => $value) {
            // Raw: a password may hold "<…>", which the console would otherwise read as formatting.
            $this->output->writeln($key.'='.$value, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
