<?php

namespace App\Filament\Pages;

use App\Billing\Income\IncomeReport;
use App\Billing\Income\IncomeReportPdf;
use App\Billing\Income\IncomeYear;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A calendar year's sales, refunds, wholesale cost and margin, month by month (P54). The same figures download as
 * CSV and as a PDF summary for the accountant, and `billing:income-export` writes them from the command line.
 * Sums only; nothing here is tax advice.
 */
class IncomeReportPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static ?int $navigationSort = 9;

    protected static ?string $slug = 'income';

    protected string $view = 'filament.pages.income-report';

    public int $year = 0;

    public function mount(): void
    {
        // The dashboard links here with ?year=; anything else opens the current year.
        $asked = request()->query('year');
        $year = is_string($asked) ? (int) $asked : 0;

        $this->year = array_key_exists($year, $this->years()) ? $year : (int) now()->year;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('Income');
    }

    public function getTitle(): string
    {
        return __('Income');
    }

    /**
     * @return array<int, string>
     */
    public function years(): array
    {
        $years = range((int) now()->year, (int) now()->year - 5);

        return array_combine($years, array_map('strval', $years));
    }

    public function report(): IncomeYear
    {
        return app(IncomeReport::class)->forYear($this->year);
    }

    public function downloadCsv(): StreamedResponse
    {
        $csv = app(IncomeReport::class)->csv($this->report());

        return response()->streamDownload(
            fn () => print $csv,
            sprintf('northname-income-%d.csv', $this->year),
            ['Content-Type' => 'text/csv'],
        );
    }

    public function downloadPdf(): StreamedResponse
    {
        $pdf = app(IncomeReportPdf::class)->render($this->report());

        return response()->streamDownload(
            fn () => print $pdf,
            IncomeReportPdf::fileName($this->year),
            ['Content-Type' => 'application/pdf'],
        );
    }
}
