<?php

namespace App\Filament\Widgets;

use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Resources\AbuseReports\AbuseReportResource;
use App\Filament\Resources\AxTasks\AxTaskResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\RegistryDrifts\RegistryDriftResource;
use App\Filament\Resources\RegistryOperations\RegistryOperationResource;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard (P45): the queues that wait for a person. Each figure opens its list.
 */
class NeedsAttention extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '60s';

    protected function getHeading(): ?string
    {
        return 'Needs attention';
    }

    protected function getColumns(): int
    {
        return 5;
    }

    protected function getStats(): array
    {
        $figures = app(DashboardFigures::class)->attention();
        $abuse = app(DashboardFigures::class)->abuse();
        $support = app(DashboardFigures::class)->support();

        return [
            Stat::make('Support requests to answer', (string) $support['waiting'])
                ->description($support['overdue'] > 0 ? "{$support['overdue']} past the answer time" : 'Waiting for our answer')
                ->color($support['overdue'] > 0 ? 'danger' : ($support['waiting'] > 0 ? 'warning' : 'gray'))
                ->url(SupportTicketResource::getUrl('index')),
            Stat::make('Registry operations for a person', (string) $figures['needs_human'])
                ->description('Refused or unreachable: retry or cancel')
                ->color($figures['needs_human'] > 0 ? 'danger' : 'gray')
                ->url(RegistryOperationResource::getUrl('index')),
            Stat::make('Waiting on a registry', (string) $figures['waiting'])
                ->description('.ax tasks and OVH orders in progress')
                ->color($figures['waiting'] > 0 ? 'warning' : 'gray')
                ->url(RegistryOperationResource::getUrl('index')),
            Stat::make('.ax tasks overdue', (string) $figures['ax_overdue'])
                ->description('Past the time Settings → Registries allows')
                ->color($figures['ax_overdue'] > 0 ? 'danger' : 'gray')
                ->url(AxTaskResource::getUrl('index')),
            Stat::make('Registry differences', (string) $figures['drift'])
                ->description('Accept the registry’s value or dismiss')
                ->color($figures['drift'] > 0 ? 'warning' : 'gray')
                ->url(RegistryDriftResource::getUrl('index')),
            Stat::make('Orders held for review', (string) $figures['review'])
                ->description('Paid, waiting for approve or reject')
                ->color($figures['review'] > 0 ? 'warning' : 'gray')
                ->url(OrderResource::getUrl('index')),
            Stat::make('Abuse reports to review', (string) $abuse['to_review'])
                ->description($abuse['overdue'] > 0 ? "{$abuse['overdue']} past the deadline" : 'Nobody has taken them yet')
                ->color($abuse['overdue'] > 0 ? 'danger' : ($abuse['to_review'] > 0 ? 'warning' : 'gray'))
                ->url(AbuseReportResource::getUrl('index')),
        ];
    }
}
