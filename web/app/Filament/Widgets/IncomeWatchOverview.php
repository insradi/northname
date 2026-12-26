<?php

namespace App\Filament\Widgets;

use App\Billing\Income\IncomeWatch;
use App\Filament\Pages\IncomeReportPage;
use App\Support\Localization\LocaleFormat;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard (P54): this year's and last year's sales against the VAT registration threshold in Settings → Billing.
 * Each figure opens that year on Billing → Income.
 */
class IncomeWatchOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 5;

    // Sales don't change by the second; the figures are added up when the dashboard opens.
    protected ?string $pollingInterval = null;

    protected function getHeading(): ?string
    {
        return __('Sales and the VAT registration threshold');
    }

    protected function getStats(): array
    {
        $watch = app(IncomeWatch::class);
        $year = (int) now()->year;

        return [
            $this->stat($watch->status($year), __(':year so far', ['year' => $year])),
            $this->stat($watch->status($year - 1), (string) ($year - 1)),
        ];
    }

    /**
     * @param  array{year: int, sales_cents: int, threshold_cents: int, percent: int, applies: bool}  $status
     */
    private function stat(array $status, string $label): Stat
    {
        $stat = Stat::make($label, LocaleFormat::money($status['sales_cents'], 'EUR', 'en'))
            ->url(IncomeReportPage::getUrl(['year' => $status['year']]));

        if (! $status['applies']) {
            return $stat
                ->description(__('VAT is charged, so the threshold no longer applies'))
                ->color('gray');
        }

        return $stat
            ->description(__(':percent % of the :threshold threshold', [
                'percent' => $status['percent'],
                'threshold' => LocaleFormat::money($status['threshold_cents'], 'EUR', 'en'),
            ]))
            ->color(match (true) {
                $status['percent'] >= 100 => 'danger',
                $status['percent'] >= 75 => 'warning',
                default => 'success',
            });
    }
}
