<?php

namespace App\Console\Commands;

use App\Helpdesk\SupportDesk;
use Illuminate\Console\Command;

class SupportHousekeeping extends Command
{
    protected $signature = 'support:remind';

    protected $description = 'Remind staff of support requests waiting past their answer time, and close answered ones that went quiet';

    public function handle(SupportDesk $desk): int
    {
        $reminded = $desk->remindOverdue();
        $closed = $desk->closeQuiet();

        $this->info("{$reminded} overdue support request(s) reminded, {$closed} quiet answered one(s) closed.");

        return self::SUCCESS;
    }
}
