<?php

namespace App\Filament\Widgets;

use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Support\Localization\LocaleFormat;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard (P45): today's orders and money, in UTC like the invoices.
 */
class TodayActivity extends StatsOverviewWidget
{
    protected static ?int $sort = 3;

    protected ?string $pollingInterval = '60s';

    protected function getHeading(): ?string
    {
        return 'Today (UTC)';
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $figures = app(DashboardFigures::class)->today();

        return [
            Stat::make('Orders placed', (string) $figures['placed'])
                ->color('gray')
                ->url(OrderResource::getUrl('index')),
            Stat::make('Orders paid', (string) $figures['paid'])
                ->description(LocaleFormat::money($figures['paid_cents'], 'EUR', 'en').' in total')
                ->color($figures['paid'] > 0 ? 'success' : 'gray')
                ->url(OrderResource::getUrl('index')),
            Stat::make('Money received', LocaleFormat::money($figures['received_cents'], 'EUR', 'en'))
                ->description('Every payment that arrived, top-ups included')
                ->color($figures['received_cents'] > 0 ? 'success' : 'gray')
                ->url(PaymentResource::getUrl('index')),
            Stat::make('New customers', (string) $figures['customers'])
                ->color('gray'),
        ];
    }
}
