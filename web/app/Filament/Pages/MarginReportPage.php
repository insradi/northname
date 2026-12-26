<?php

namespace App\Filament\Pages;

use App\Pricing\MarginReport;
use App\Pricing\MarginRow;
use App\Promotions\PromoLoss;
use App\Promotions\PromoLosses;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * What every ending earns, and where pricing needs attention. `pricing:check-margins` warns about the same
 * problems daily.
 */
class MarginReportPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'margin-report';

    protected string $view = 'filament.pages.margin-report';

    public static function getNavigationGroup(): ?string
    {
        return __('Catalogue');
    }

    public static function getNavigationLabel(): string
    {
        return __('Margins');
    }

    public function getTitle(): string
    {
        return __('Margins');
    }

    /**
     * @return list<MarginRow>
     */
    public function rows(): array
    {
        return app(MarginReport::class)->rows();
    }

    public function problemCount(): int
    {
        return count(app(MarginReport::class)->problems());
    }

    /**
     * Endings that promo codes sell below cost (P71).
     *
     * @return list<PromoLoss>
     */
    public function promoLosses(): array
    {
        return app(PromoLosses::class)->find();
    }
}
