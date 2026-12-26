<?php

namespace App\Console\Commands;

use App\Billing\Vat\OssReport;
use Illuminate\Console\Command;

/**
 * The quarterly OSS figures as CSV, for the owner or an accountant (P35). The same numbers are on the admin page
 * Billing → OSS report; this is the copy that can be piped into a file or an email.
 */
class OssExport extends Command
{
    protected $signature = 'billing:oss-export
                            {--year= : Calendar year, default the quarter that has just ended}
                            {--quarter= : 1-4}
                            {--path= : Write to this file instead of standard output}';

    protected $description = 'Export the quarterly One Stop Shop VAT figures as CSV';

    public function handle(OssReport $report): int
    {
        $previous = now()->subMonths(3);
        $year = (int) ($this->option('year') ?? $previous->year);
        $quarter = (int) ($this->option('quarter') ?? $previous->quarter);

        if ($quarter < 1 || $quarter > 4) {
            $this->error('The quarter must be 1, 2, 3 or 4.');

            return self::FAILURE;
        }

        $csv = $report->csv($year, $quarter);
        $path = $this->option('path');

        if (! is_string($path) || $path === '') {
            $this->line(rtrim($csv, "\n"));

            return self::SUCCESS;
        }

        file_put_contents($path, $csv);
        $this->info(sprintf('Wrote %d Q%d to %s.', $year, $quarter, $path));

        return self::SUCCESS;
    }
}
