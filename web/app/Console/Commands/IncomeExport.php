<?php

namespace App\Console\Commands;

use App\Billing\Income\IncomeReport;
use App\Billing\Income\IncomeReportPdf;
use Illuminate\Console\Command;

/**
 * A calendar year's income summary for the tax return (P54), as CSV or as the PDF for the accountant. The same figures
 * are on the admin page Billing → Income; this is the copy that goes into a file or an email.
 */
class IncomeExport extends Command
{
    protected $signature = 'billing:income-export
                            {--year= : Calendar year, default last year (the one a tax return is for)}
                            {--format=csv : csv or pdf}
                            {--path= : Write to this file instead of standard output (needed for pdf)}';

    protected $description = 'Export a year\'s sales, refunds, wholesale cost and margin for the accountant';

    public function handle(IncomeReport $income, IncomeReportPdf $pdf): int
    {
        $year = (int) ($this->option('year') ?? now()->subYear()->year);
        $format = (string) $this->option('format');
        $path = $this->option('path');

        if (! in_array($format, ['csv', 'pdf'], true)) {
            $this->error('The format must be csv or pdf.');

            return self::FAILURE;
        }

        if ($year < 2000 || $year > (int) now()->year) {
            $this->error('The year must be between 2000 and this year.');

            return self::FAILURE;
        }

        $report = $income->forYear($year);

        if (! is_string($path) || $path === '') {
            if ($format === 'pdf') {
                $this->error('A PDF needs --path=<file>.');

                return self::FAILURE;
            }

            foreach (explode("\n", rtrim($income->csv($report), "\n")) as $line) {
                $this->line($line);
            }

            return self::SUCCESS;
        }

        file_put_contents($path, $format === 'pdf' ? $pdf->render($report) : $income->csv($report));
        $this->info(sprintf('Wrote the %d summary as %s to %s.', $year, strtoupper($format), $path));

        return self::SUCCESS;
    }
}
