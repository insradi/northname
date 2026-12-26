<?php

namespace App\Console\Commands;

use App\ClientArea\HolderDataReminders;
use Illuminate\Console\Command;

class SendHolderDataReminders extends Command
{
    protected $signature = 'details:yearly {--limit=200 : Accounts at most in one run}';

    protected $description = 'Ask each account once a year to confirm or correct its holder details (WDRP, M68)';

    public function handle(HolderDataReminders $reminders): int
    {
        $sent = 0;

        foreach ($reminders->due(limit: max(1, (int) $this->option('limit'))) as $account) {
            if ($reminders->send($account) !== null) {
                $sent++;
            }
        }

        $this->info("{$sent} account(s) asked to confirm their holder details.");

        return self::SUCCESS;
    }
}
