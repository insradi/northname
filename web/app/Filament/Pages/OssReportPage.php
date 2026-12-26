<?php

namespace App\Filament\Pages;

use App\Billing\Vat\OssReport;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The quarterly One Stop Shop figures (P35): what was sold to consumers in each EU country, at which rate, and how
 * much VAT that means. Northname files nothing automatically; this is what the owner or an accountant types into the
 * OSS return. `billing:oss-export` writes the same figures from the command line.
 */
class OssReportPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'oss-report';

    protected string $view = 'filament.pages.oss-report';

    public int $year = 0;

    public int $quarter = 0;

    public function mount(): void
    {
        // The quarter that has just ended is the one being declared.
        $previous = now()->subMonths(3);
        $this->year = (int) $previous->year;
        $this->quarter = (int) $previous->quarter;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('OSS report');
    }

    public function getTitle(): string
    {
        return __('OSS report');
    }

    /**
     * @return array<int, string>
     */
    public function years(): array
    {
        $years = range((int) now()->year, (int) now()->year - 5);

        return array_combine($years, array_map('strval', $years));
    }

    /**
     * @return array{from: string, to: string, rows: list<array{country: string, rate_bp: int, net_cents: int, vat_cents: int, invoices: int}>, totals: array{net_cents: int, vat_cents: int}}
     */
    public function report(): array
    {
        return app(OssReport::class)->forQuarter($this->year, $this->quarter);
    }

    public function download(): StreamedResponse
    {
        $csv = app(OssReport::class)->csv($this->year, $this->quarter);

        return response()->streamDownload(
            fn () => print $csv,
            sprintf('oss-%d-q%d.csv', $this->year, $this->quarter),
            ['Content-Type' => 'text/csv'],
        );
    }
}
