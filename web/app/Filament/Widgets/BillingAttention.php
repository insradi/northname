<?php

namespace App\Filament\Widgets;

use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\BankEntries\BankEntryResource;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Filament\Resources\Refunds\RefundResource;
use App\Support\Localization\LocaleFormat;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard (P45): money that waits for a customer or for staff.
 */
class BillingAttention extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    protected ?string $pollingInterval = '60s';

    protected function getHeading(): ?string
    {
        return 'Billing';
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $figures = app(DashboardFigures::class)->billing();

        return [
            Stat::make('Payment requests open', (string) $figures['open_requests'])
                ->description(LocaleFormat::money($figures['open_cents'], 'EUR', 'en').' waiting to be paid')
                ->color('gray')
                ->url(PaymentRequestResource::getUrl('index')),
            Stat::make('Bank lines to place', (string) $figures['bank_lines'])
                ->description('Arrived without a reference that matched')
                ->color($figures['bank_lines'] > 0 ? 'warning' : 'gray')
                ->url(BankEntryResource::getUrl('index')),
            Stat::make('Refunds to send', (string) $figures['refunds_pending'])
                ->description('Waiting for a bank transfer or a claim')
                ->color($figures['refunds_pending'] > 0 ? 'warning' : 'gray')
                ->url(RefundResource::getUrl('index')),
            Stat::make('Frozen accounts', (string) $figures['frozen'])
                ->description('After a chargeback')
                ->color($figures['frozen'] > 0 ? 'danger' : 'gray')
                ->url(AccountResource::getUrl('index')),
        ];
    }
}
