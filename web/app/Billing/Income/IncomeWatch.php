<?php

namespace App\Billing\Income;

use App\Models\IncomeThresholdAlert;
use App\Models\User;
use App\Settings\Groups\BillingSettings;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * The VAT registration threshold (P54). A small seller may sell without VAT in many countries, but only while a calendar
 * year's sales stay under a threshold: the one in Settings → Billing (as delivered Finland's, €20 000 from 2025). The
 * watch compares the year's sales so far with it and warns staff once at each level: 75 %, 90 % and the threshold
 * itself.
 *
 * Only sums: what the figure means for Northname is for an accountant to say, and every warning says so. While VAT
 * is charged the threshold no longer applies, so nothing is sent then. Admin-facing, so English only.
 */
class IncomeWatch
{
    public const LEVELS = [75, 90, 100];

    public function __construct(
        private readonly IncomeReport $report,
        private readonly BillingSettings $settings,
    ) {}

    /**
     * Sales less refunds for the year (so far, for the current one) against the threshold.
     *
     * @return array{year: int, sales_cents: int, threshold_cents: int, percent: int, applies: bool}
     */
    public function status(int $year): array
    {
        $sales = $this->report->netSalesCents($year);
        $threshold = $this->settings->vatThresholdCents();

        return [
            'year' => $year,
            'sales_cents' => $sales,
            'threshold_cents' => $threshold,
            'percent' => $threshold > 0 ? intdiv(max(0, $sales) * 100, $threshold) : 0,
            'applies' => ! $this->settings->vatEnabled(),
        ];
    }

    /**
     * Warns staff the first time this year's sales reach each level; safe to run as often as the scheduler likes.
     * When sales jump past several levels at once, one warning is sent, for the highest.
     *
     * @return int|null The level staff were warned about just now, if any
     */
    public function check(): ?int
    {
        $status = $this->status((int) now()->year);

        if (! $status['applies'] || $status['threshold_cents'] <= 0) {
            return null;
        }

        $reached = [];

        foreach (self::LEVELS as $level) {
            if ($status['sales_cents'] * 100 < $status['threshold_cents'] * $level) {
                continue;
            }

            $alert = IncomeThresholdAlert::query()->firstOrCreate(
                ['year' => $status['year'], 'level_percent' => $level],
                ['sales_cents' => $status['sales_cents'], 'threshold_cents' => $status['threshold_cents']],
            );

            if ($alert->wasRecentlyCreated) {
                $reached[] = $level;
            }
        }

        if ($reached === []) {
            return null;
        }

        $level = max($reached);
        $this->warn($status, $level);

        return $level;
    }

    /**
     * @param  array{year: int, sales_cents: int, threshold_cents: int, percent: int, applies: bool}  $status
     */
    private function warn(array $status, int $level): void
    {
        $sales = LocaleFormat::money($status['sales_cents'], 'EUR', 'en');
        $threshold = LocaleFormat::money($status['threshold_cents'], 'EUR', 'en');

        Log::warning('Sales are nearing or over the VAT registration threshold.', [
            'year' => $status['year'],
            'level_percent' => $level,
            'sales_cents' => $status['sales_cents'],
            'threshold_cents' => $status['threshold_cents'],
        ]);
        Audit::record('billing.vat_threshold', null, [
            'year' => $status['year'],
            'level_percent' => $level,
            'sales_cents' => $status['sales_cents'],
            'threshold_cents' => $status['threshold_cents'],
        ]);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty()) {
            return;
        }

        if ($level >= 100) {
            $title = sprintf('Sales in %d have passed the VAT registration threshold', $status['year']);
            $body = sprintf('Paid orders less refunds come to %s this year, over the %s threshold in Settings → Billing. Ask an accountant now whether Northname must register for VAT and start charging it.', $sales, $threshold);
        } else {
            $title = sprintf('Sales in %d have reached %d %% of the VAT registration threshold', $status['year'], $status['percent']);
            $body = sprintf('Paid orders less refunds come to %s this year, against the %s threshold in Settings → Billing. Ask an accountant what reaching it would mean for Northname before it happens.', $sales, $threshold);
        }

        $notification = Notification::make()
            ->title($title)
            ->body($body.' These are sums of Northname\'s own records, not tax advice.');

        ($level >= 100 ? $notification->danger() : $notification->warning())->sendToDatabase($staff);
    }
}
