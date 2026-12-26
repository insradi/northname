<?php

namespace App\Billing\Income;

use App\Support\Pdf;
use Illuminate\Support\Facades\View;

/**
 * The yearly income summary as a PDF (P54), for the shop's accountant. English, like the rest of the admin, with the same
 * logo and typefaces as the invoices; everything it needs is on this server, so nothing is fetched while rendering.
 */
class IncomeReportPdf
{
    public static function fileName(int $year): string
    {
        return sprintf('northname-income-%d.pdf', $year);
    }

    public function html(IncomeYear $report): string
    {
        return View::make('billing.income-report', [
            'report' => $report,
            'logo' => resource_path('brand/invoice-logo.png'),
            'fonts' => resource_path('brand/fonts'),
            'generatedAt' => now(),
        ])->render();
    }

    public function render(IncomeYear $report): string
    {
        return Pdf::fromHtml($this->html($report));
    }
}
