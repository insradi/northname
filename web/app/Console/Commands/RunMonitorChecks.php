<?php

namespace App\Console\Commands;

use App\Enums\MonitorStatus;
use App\Monitoring\Monitor;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Monitoring (P04), every five minutes from the schedule: runs every check this environment runs, records each answer
 * and alerts staff when a failure has lasted. Run by hand, it prints what each check found, and ends with 1 when one fails.
 */
class RunMonitorChecks extends Command
{
    protected $signature = 'monitor:check {--scheduled : A check that fails is no fault of this run: staff hear of it another way}';

    protected $description = 'Run the monitoring checks, record their answers and alert staff about failures';

    public function handle(Monitor $monitor): int
    {
        $failing = 0;

        foreach ($monitor->run() as ['check' => $check, 'result' => $result]) {
            $failing += $result->status === MonitorStatus::Failing ? 1 : 0;
            $this->line(OutputFormatter::escape(sprintf('%-8s %-36s %s', strtoupper($result->status->value), $check->label(), $result->message)));
        }

        return $failing === 0 || (bool) $this->option('scheduled') ? self::SUCCESS : self::FAILURE;
    }
}
