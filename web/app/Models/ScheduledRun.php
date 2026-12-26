<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How one scheduled command is doing (P56): when it last ended well and when it last didn't. App\Monitoring\ScheduledRuns
 * keeps it.
 *
 * @property string $command
 * @property Carbon $expected_from
 * @property ?Carbon $ended_well_at
 * @property ?Carbon $failed_at
 * @property ?string $problem
 */
#[Fillable(['command', 'expected_from', 'ended_well_at', 'failed_at', 'problem'])]
class ScheduledRun extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expected_from' => 'datetime',
            'ended_well_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }
}
