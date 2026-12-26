<?php

namespace App\Console\Commands;

use App\Models\OwnRenewal;
use App\OwnRenewals\OwnRenewals;
use Illuminate\Console\Command;

class CheckOwnRenewals extends Command
{
    protected $signature = 'own-renewals:check {--no-reminders : Only bring the rows found automatically up to date}';

    protected $description = 'Find what Northname itself must renew or pay, remind staff, and print the calendar';

    public function handle(OwnRenewals $renewals): int
    {
        $found = $renewals->detect();
        $sent = $this->option('no-reminders') ? 0 : $renewals->remind();

        $this->table(
            ['Due', 'When', 'What', 'Problem'],
            OwnRenewal::query()->orderByRaw('due_on is null')->orderBy('due_on')->get()
                ->map(fn (OwnRenewal $renewal): array => [
                    $renewal->due_on?->toDateString() ?? '-',
                    OwnRenewals::when($renewal->daysLeft(), $renewal->problem !== null),
                    (string) $renewal->getAttribute('title'),
                    $renewal->problem ?? '',
                ])
                ->all(),
        );

        $this->info("{$found} found automatically, {$sent} reminder(s) sent.");

        return self::SUCCESS;
    }
}
