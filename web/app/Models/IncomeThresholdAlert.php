<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A VAT registration threshold warning staff were sent (P54): one per level and calendar year, with the figures it
 * was sent for.
 *
 * @property int $year
 * @property int $level_percent
 * @property int $sales_cents
 * @property int $threshold_cents
 */
#[Fillable(['year', 'level_percent', 'sales_cents', 'threshold_cents'])]
class IncomeThresholdAlert extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'level_percent' => 'integer',
            'sales_cents' => 'integer',
            'threshold_cents' => 'integer',
        ];
    }
}
