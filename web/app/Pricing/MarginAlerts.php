<?php

namespace App\Pricing;

use App\Filament\Dashboard\DashboardFigures;
use App\Models\User;
use App\Promotions\PromoLoss;
use App\Promotions\PromoLosses;
use App\Support\Audit;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Warns staff when an ending would be sold at or below cost, or under its minimum margin. Run daily and after every
 * cost sync (P21), so a wholesale price rise can't quietly turn sales into losses. Promo codes may go below the margin, and
 * where they go below cost staff hear of it too (P71). But somebody wanted those, so they are no failure for the monitoring to
 * raise the alarm about, and never hide one. Admin-facing: English only.
 */
class MarginAlerts
{
    public function __construct(
        private readonly MarginReport $report,
        private readonly PromoLosses $promos,
    ) {}

    /**
     * @return list<MarginRow|PromoLoss> The problems that were reported
     */
    public function check(): array
    {
        $rows = $this->report->problems();
        $losses = $this->promos->find();
        $losing = array_filter($rows, fn (MarginRow $row): bool => $row->problem === MarginRow::NEGATIVE);
        // The worst first, because the message names only a few.
        $problems = [...$losing, ...$losses, ...array_filter($rows, fn (MarginRow $row): bool => $row->problem !== MarginRow::NEGATIVE)];

        // The admin dashboard shows the last result (P45) rather than working it out on every visit.
        DashboardFigures::rememberMargins(count($problems), count($losing), count($losses));

        if ($problems === []) {
            return [];
        }

        $summary = implode(', ', array_map(
            fn (MarginRow|PromoLoss $problem): string => $problem instanceof PromoLoss
                ? sprintf('.%s %s with %s (€%s below cost)', $problem->ending, $problem->action->value, $problem->codes, number_format(-$problem->marginCents() / 100, 2, '.', ''))
                : sprintf('.%s %s %dy (%s)', $problem->tld, $problem->action->value, $problem->years, str_replace('_', ' ', $problem->problem)),
            array_slice($problems, 0, 8),
        ));

        Log::warning('Pricing problems found.', ['count' => count($problems), 'losing_money' => count($losing)]);
        Audit::record('pricing.margin_problem', null, [
            'problems' => count($problems),
            'losing_money' => count($losing),
            ...$losses === [] ? [] : ['promo_codes' => count($losses)],
        ]);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            $notification = Notification::make()
                ->title(match (true) {
                    $losing !== [] => 'Some endings would be sold below cost',
                    $losses !== [] => 'Promo codes sell below cost',
                    default => 'Pricing needs attention',
                })
                ->body($summary.(count($problems) > 8 ? ', …' : ''));

            ($losing === [] ? $notification->warning() : $notification->danger())->sendToDatabase($staff);
        }

        return $problems;
    }
}
