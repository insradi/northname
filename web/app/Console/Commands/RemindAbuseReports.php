<?php

namespace App\Console\Commands;

use App\Abuse\AbuseReports;
use Illuminate\Console\Command;

class RemindAbuseReports extends Command
{
    protected $signature = 'abuse:remind';

    protected $description = 'Remind staff of abuse reports nobody has taken by their deadline';

    public function handle(AbuseReports $reports): int
    {
        $reminded = $reports->remindOverdue();

        $this->info("{$reminded} overdue abuse report(s) reminded.");

        return self::SUCCESS;
    }
}
