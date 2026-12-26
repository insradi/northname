<?php

namespace App\Filament\Dashboard;

use App\Enums\AbuseCategory;
use App\Enums\AbuseReportStatus;
use App\Enums\AxTaskStatus;
use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use App\Enums\BankEntryStatus;
use App\Enums\DriftStatus;
use App\Enums\MailStatus;
use App\Enums\MonitorStatus;
use App\Enums\NodeJobStatus;
use App\Enums\OrderRiskStatus;
use App\Enums\PaymentRequestStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RegistryCheckStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\SupportTicketStatus;
use App\Models\AbuseReport;
use App\Models\Account;
use App\Models\AxTask;
use App\Models\BackupRun;
use App\Models\BankStatementEntry;
use App\Models\MailLog;
use App\Models\MonitorCheck;
use App\Models\NodeJob;
use App\Models\Order;
use App\Models\OwnRenewal;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\RegistryOperation;
use App\Models\SupportTicket;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Settings\Groups\BackupSettings;
use App\Support\ServerRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Everything the admin dashboard counts (P45), in one place so the widgets and their tests agree. Plain database
 * counts: nothing here asks a registry or a gateway while the page loads. The Dynadot balance and the margin check are
 * the readings their own daily jobs left behind (remember()).
 */
class DashboardFigures
{
    public const DYNADOT_BALANCE = 'dashboard:dynadot-balance';

    public const MARGINS = 'dashboard:margins';

    /**
     * Queues that wait for a person.
     *
     * @return array{needs_human: int, waiting: int, ax_overdue: int, drift: int, review: int}
     */
    public function attention(): array
    {
        return [
            'needs_human' => RegistryOperation::query()->where('status', RegistryOperationStatus::NeedsHuman->value)->count(),
            'waiting' => RegistryOperation::query()->where('status', RegistryOperationStatus::Waiting->value)->count(),
            'ax_overdue' => AxTask::query()
                ->whereIn('status', [AxTaskStatus::Open->value, AxTaskStatus::InProgress->value])
                ->where('due_at', '<=', now())
                ->count(),
            'drift' => RegistryDrift::query()->where('status', DriftStatus::Open->value)->count(),
            'review' => Order::query()->where('risk_status', OrderRiskStatus::Review->value)->count(),
        ];
    }

    /**
     * Money waiting on staff or on customers.
     *
     * @return array{open_requests: int, open_cents: int, bank_lines: int, refunds_pending: int, frozen: int}
     */
    public function billing(): array
    {
        $open = PaymentRequest::query()->where('status', PaymentRequestStatus::Open->value);

        return [
            'open_requests' => (clone $open)->count(),
            'open_cents' => (int) (clone $open)->sum('amount_cents'),
            'bank_lines' => BankStatementEntry::query()->where('status', BankEntryStatus::Unmatched->value)->count(),
            'refunds_pending' => Refund::query()->where('status', RefundStatus::Pending->value)->count(),
            'frozen' => Account::query()->whereNotNull('frozen_at')->count(),
        ];
    }

    /**
     * Today, in UTC like the invoices and the income report.
     *
     * @return array{placed: int, paid: int, paid_cents: int, received_cents: int, customers: int}
     */
    public function today(): array
    {
        $start = CarbonImmutable::now('UTC')->startOfDay();
        $paid = Order::query()->where('paid_at', '>=', $start);

        return [
            'placed' => Order::query()->where('placed_at', '>=', $start)->count(),
            'paid' => (clone $paid)->count(),
            'paid_cents' => (int) (clone $paid)->sum('total_cents'),
            'received_cents' => (int) Payment::query()
                ->where('received_at', '>=', $start)
                ->whereIn('status', [PaymentStatus::Completed->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value])
                ->sum('amount_cents'),
            'customers' => User::query()->where('is_staff', false)->where('created_at', '>=', $start)->count(),
        ];
    }

    /**
     * Things that stop work if nobody notices.
     *
     * @return array{node_jobs_failed: int, registry_checks_failed: int, mail_failed: int, undeliverable: int}
     */
    public function health(): array
    {
        $day = now()->subDay();

        return [
            'node_jobs_failed' => NodeJob::query()
                ->whereIn('status', [NodeJobStatus::Failed->value, NodeJobStatus::Expired->value])
                ->where('updated_at', '>=', $day)
                ->count(),
            'registry_checks_failed' => RegistryCheck::query()
                ->where('status', RegistryCheckStatus::Failed->value)
                ->where('started_at', '>=', $day)
                ->count(),
            'mail_failed' => MailLog::query()->where('status', MailStatus::Failed->value)->where('created_at', '>=', $day)->count(),
            'undeliverable' => UndeliverableEmail::query()->whereNull('cleared_at')->count(),
        ];
    }

    /**
     * The last Dynadot balance its daily check read, or null before the first one.
     *
     * @return array{balance_cents: int|null, limit_cents: int, low: bool, checked_at: string}|null
     */
    public function dynadotBalance(): ?array
    {
        $reading = Cache::get(self::DYNADOT_BALANCE);

        if (! is_array($reading) || ! is_int($reading['limit_cents'] ?? null) || ! is_string($reading['checked_at'] ?? null)) {
            return null;
        }

        return [
            'balance_cents' => is_int($reading['balance_cents'] ?? null) ? $reading['balance_cents'] : null,
            'limit_cents' => $reading['limit_cents'],
            'low' => ($reading['low'] ?? false) === true,
            'checked_at' => $reading['checked_at'],
        ];
    }

    /**
     * What the last margin check found, or null before the first one: all problems, regular prices at or below cost, and prices
     * that promo codes put below it (P71).
     *
     * @return array{problems: int, losing: int, promo: int, checked_at: string}|null
     */
    public function margins(): ?array
    {
        $reading = Cache::get(self::MARGINS);

        if (! is_array($reading) || ! is_int($reading['problems'] ?? null) || ! is_string($reading['checked_at'] ?? null)) {
            return null;
        }

        return [
            'problems' => $reading['problems'],
            'losing' => is_int($reading['losing'] ?? null) ? $reading['losing'] : 0,
            'promo' => is_int($reading['promo'] ?? null) ? $reading['promo'] : 0,
            'checked_at' => $reading['checked_at'],
        ];
    }

    /**
     * Abuse reports nobody has taken yet, and those of them past their review deadline (P48). The restricted queue is
     * not counted here: its reports reach only the roles that handle it.
     *
     * @return array{to_review: int, overdue: int}
     */
    public function abuse(): array
    {
        $waiting = fn () => AbuseReport::query()
            ->where('status', AbuseReportStatus::New->value)
            ->where('category', '!=', AbuseCategory::Csam->value);

        return [
            'to_review' => $waiting()->count(),
            'overdue' => $waiting()->where('respond_by', '<=', now())->count(),
        ];
    }

    /**
     * Support requests waiting for our answer, and those of them past their answer time (P58).
     *
     * @return array{waiting: int, overdue: int}
     */
    public function support(): array
    {
        $waiting = fn () => SupportTicket::query()->where('status', SupportTicketStatus::Open->value);

        return [
            'waiting' => $waiting()->count(),
            'overdue' => $waiting()->where('respond_by', '<=', now())->count(),
        ];
    }

    /**
     * Our renewals (P55): due within 30 days (overdue ones included), overdue, and rows the last check couldn't read.
     *
     * @return array{due_soon: int, overdue: int, problems: int}
     */
    public function ownRenewals(): array
    {
        $today = CarbonImmutable::now('UTC');

        return [
            'due_soon' => OwnRenewal::query()->whereNotNull('due_on')->where('due_on', '<=', $today->addDays(30)->toDateString())->count(),
            'overdue' => OwnRenewal::query()->whereNotNull('due_on')->where('due_on', '<', $today->toDateString())->count(),
            'problems' => OwnRenewal::query()->whereNotNull('problem')->count(),
        ];
    }

    /**
     * Off-site backups (P04): whether this environment runs them, whether they are on, the last good backup and whether
     * the latest one failed.
     *
     * @return array{owner: bool, enabled: bool, last_good_at: ?CarbonImmutable, last_failed: bool}
     */
    public function backups(): array
    {
        $backups = fn () => BackupRun::query()->where('kind', BackupKind::Backup->value);
        $good = $backups()->where('status', BackupRunStatus::Succeeded->value)->latest('finished_at')->first()?->finished_at;
        $latest = $backups()->whereIn('status', [BackupRunStatus::Succeeded->value, BackupRunStatus::Failed->value])->latest('finished_at')->latest('id')->first();

        return [
            'owner' => ServerRole::ownsServer(),
            'enabled' => app(BackupSettings::class)->enabled(),
            'last_good_at' => $good === null ? null : CarbonImmutable::instance($good),
            'last_failed' => $latest !== null && $latest->status === BackupRunStatus::Failed,
        ];
    }

    /**
     * Monitoring's latest answers (P04): how many checks fail, warn or don't know, and when they last ran.
     *
     * @return array{failing: int, warning: int, unknown: int, checked_at: ?CarbonImmutable}
     */
    public function monitoring(): array
    {
        $counts = MonitorCheck::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $checked = MonitorCheck::query()->max('checked_at');

        return [
            'failing' => (int) ($counts[MonitorStatus::Failing->value] ?? 0),
            'warning' => (int) ($counts[MonitorStatus::Warning->value] ?? 0),
            'unknown' => (int) ($counts[MonitorStatus::Unknown->value] ?? 0),
            'checked_at' => is_string($checked) ? CarbonImmutable::parse($checked) : null,
        ];
    }

    public static function rememberDynadotBalance(?int $balanceCents, int $limitCents, bool $low): void
    {
        Cache::put(self::DYNADOT_BALANCE, [
            'balance_cents' => $balanceCents,
            'limit_cents' => $limitCents,
            'low' => $low,
            'checked_at' => now()->toIso8601String(),
        ], now()->addDays(3));
    }

    public static function rememberMargins(int $problems, int $losing, int $promo = 0): void
    {
        Cache::put(self::MARGINS, ['problems' => $problems, 'losing' => $losing, 'promo' => $promo, 'checked_at' => now()->toIso8601String()], now()->addDays(3));
    }
}
