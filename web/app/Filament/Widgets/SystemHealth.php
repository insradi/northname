<?php

namespace App\Filament\Widgets;

use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Pages\MarginReportPage;
use App\Filament\Resources\BackupRuns\BackupRunResource;
use App\Filament\Resources\MailLogs\MailLogResource;
use App\Filament\Resources\MonitorChecks\MonitorCheckResource;
use App\Filament\Resources\OwnRenewals\OwnRenewalResource;
use App\Filament\Resources\RegistryDrifts\RegistryDriftResource;
use App\Filament\Resources\UndeliverableEmails\UndeliverableEmailResource;
use App\Models\NodeStatus;
use App\Support\Localization\LocaleFormat;
use App\Support\ServerRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard (P45): what stops work when nobody notices. Node's heartbeat, the last Dynadot balance and margin check
 * (their daily jobs leave the readings), failures of the last day, and since P04 the last off-site backup and what
 * monitoring last found. Nothing here calls out while the page loads.
 */
class SystemHealth extends StatsOverviewWidget
{
    protected static ?int $sort = 4;

    protected ?string $pollingInterval = '60s';

    protected function getHeading(): ?string
    {
        return 'Health';
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $figures = app(DashboardFigures::class);
        $health = $figures->health();
        $node = NodeStatus::current();
        $heartbeat = $node?->getAttribute('last_heartbeat_at');
        $online = $node?->isOnline() ?? false;
        $balance = $figures->dynadotBalance();
        $margins = $figures->margins();
        $own = $figures->ownRenewals();

        // Only a .fi registrar has node (P75).
        $registry = ! config()->boolean('northname.node_api.in_use') ? [] : [
            Stat::make('EPP worker (node)', $online ? 'online' : 'offline')
                ->description(($heartbeat instanceof CarbonInterface ? 'Last heartbeat '.$heartbeat->diffForHumans() : 'No heartbeat yet')
                    .($health['node_jobs_failed'] > 0 ? ", {$health['node_jobs_failed']} job(s) failed in 24 h" : ''))
                ->color($online ? ($health['node_jobs_failed'] > 0 ? 'warning' : 'success') : 'danger'),
            Stat::make('Traficom EPP', $node === null ? '-' : ($node->epp_connected ? 'connected' : 'not connected'))
                ->description($node === null || $node->environment === null ? 'Node has not reported' : 'Environment: '.$node->environment)
                ->color($node !== null && $node->epp_connected ? 'success' : 'warning'),
        ];

        return [
            ...$registry,
            Stat::make('Dynadot balance', $balance === null || $balance['balance_cents'] === null ? '-' : LocaleFormat::money($balance['balance_cents'], 'EUR', 'en'))
                ->description($balance === null ? 'Not checked yet (daily)' : 'Checked '.CarbonImmutable::parse($balance['checked_at'])->diffForHumans().', warning below '.LocaleFormat::money($balance['limit_cents'], 'EUR', 'en'))
                ->color($balance === null ? 'gray' : ($balance['low'] ? 'danger' : 'success')),
            Stat::make('Pricing problems', $margins === null ? '-' : (string) $margins['problems'])
                ->description(match (true) {
                    $margins === null => 'Not checked yet (daily)',
                    $margins['losing'] > 0 => "{$margins['losing']} would sell below cost",
                    $margins['promo'] > 0 => "{$margins['promo']} below cost with a promo code",
                    default => 'Checked '.CarbonImmutable::parse($margins['checked_at'])->diffForHumans(),
                })
                ->color($margins === null ? 'gray' : ($margins['losing'] > 0 ? 'danger' : ($margins['problems'] > 0 ? 'warning' : 'success')))
                ->url(MarginReportPage::getUrl()),
            Stat::make('Registry checks failed', (string) $health['registry_checks_failed'])
                ->description('Reconciliation runs in the last 24 h')
                ->color($health['registry_checks_failed'] > 0 ? 'danger' : 'gray')
                ->url(RegistryDriftResource::getUrl('index')),
            Stat::make('Emails that failed', (string) $health['mail_failed'])
                ->description('Not accepted by the mail server, last 24 h')
                ->color($health['mail_failed'] > 0 ? 'danger' : 'gray')
                ->url(MailLogResource::getUrl('index')),
            Stat::make('Undeliverable addresses', (string) $health['undeliverable'])
                ->description('Bounced for good or marked as spam')
                ->color($health['undeliverable'] > 0 ? 'warning' : 'gray')
                ->url(UndeliverableEmailResource::getUrl('index')),
            Stat::make('Our renewals due in 30 days', (string) $own['due_soon'])
                ->description(match (true) {
                    $own['overdue'] > 0 => "{$own['overdue']} overdue",
                    $own['problems'] > 0 => "{$own['problems']} could not be checked",
                    default => 'Domain, certificates, fees and balances',
                })
                ->color($own['overdue'] > 0 ? 'danger' : ($own['due_soon'] > 0 || $own['problems'] > 0 ? 'warning' : 'success'))
                ->url(OwnRenewalResource::getUrl('index')),
            $this->backupStat($figures->backups()),
            $this->monitoringStat($figures->monitoring()),
        ];
    }

    /**
     * @param  array{owner: bool, enabled: bool, last_good_at: ?CarbonImmutable, last_failed: bool}  $backups
     */
    private function backupStat(array $backups): Stat
    {
        $last = $backups['last_good_at'];
        $stale = $last !== null && $last->lessThan(now()->subHours(config()->integer('northname.backups.max_age_hours')));

        return Stat::make('Off-site backup', match (true) {
            ! $backups['owner'] => '-',
            ! $backups['enabled'] => 'off',
            default => $last === null ? 'none yet' : $last->diffForHumans(),
        })
            ->description(match (true) {
                ! $backups['owner'] => 'Run by '.ServerRole::owner(),
                ! $backups['enabled'] => 'Settings → Backups',
                $backups['last_failed'] => 'The latest backup failed',
                default => 'Last good backup',
            })
            ->color(match (true) {
                ! $backups['owner'] => 'gray',
                ! $backups['enabled'] || $last === null => 'warning',
                $backups['last_failed'] || $stale => 'danger',
                default => 'success',
            })
            ->url(BackupRunResource::getUrl('index'));
    }

    /**
     * @param  array{failing: int, warning: int, unknown: int, checked_at: ?CarbonImmutable}  $monitoring
     */
    private function monitoringStat(array $monitoring): Stat
    {
        $checked = $monitoring['checked_at'];

        return Stat::make('Monitoring', match (true) {
            $checked === null => '-',
            $monitoring['failing'] > 0 => "{$monitoring['failing']} failing",
            default => 'all clear',
        })
            ->description($checked === null
                ? 'Not run yet (every five minutes)'
                : ($monitoring['warning'] > 0 ? "{$monitoring['warning']} warning(s), " : '').'checked '.$checked->diffForHumans())
            ->color(match (true) {
                $checked === null => 'gray',
                $monitoring['failing'] > 0 => 'danger',
                $monitoring['warning'] > 0 || $monitoring['unknown'] > 0 => 'warning',
                default => 'success',
            })
            ->url(MonitorCheckResource::getUrl('index'));
    }
}
