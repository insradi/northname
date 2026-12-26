<?php

namespace App\Monitoring\Checks;

use App\Filament\Dashboard\DashboardFigures;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;

/**
 * Prices at or below cost (P04, asked for by P15), from the daily margin check's last reading: a sale at a loss is
 * worth an email, an ending without a markup rule only a warning (it simply can't be sold). So is a promo code that sells below
 * cost (P71): somebody decided that, and an alarm that rings for a whole campaign would hide a real one.
 */
class Margins extends BaseCheck
{
    public function __construct(private readonly DashboardFigures $figures) {}

    public function key(): string
    {
        return 'margins';
    }

    public function label(): string
    {
        return 'Prices and margins';
    }

    public function remindHours(): int
    {
        return 24;
    }

    public function run(): CheckResult
    {
        $margins = $this->figures->margins();

        if ($margins === null) {
            return CheckResult::unknown('The daily margin check (pricing:check-margins) hasn’t left a reading yet.');
        }

        if ($margins['losing'] > 0) {
            return CheckResult::failing("{$margins['losing']} price(s) at or below wholesale cost (Admin → Catalogue → Margins).");
        }

        $others = $margins['problems'] - $margins['promo'];
        $words = array_filter([
            $others > 0 ? "{$others} pricing problem(s): endings without a markup rule or with a thin margin" : null,
            $margins['promo'] > 0 ? "{$margins['promo']} price(s) below cost with a promo code" : null,
        ]);

        if ($words !== []) {
            return CheckResult::warning(ucfirst(implode('; ', $words)).' (Admin → Catalogue → Margins).');
        }

        return CheckResult::ok('No pricing problems at the last daily check.');
    }
}
