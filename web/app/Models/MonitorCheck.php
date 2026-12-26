<?php

namespace App\Models;

use App\Enums\MonitorStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The latest answer of one monitoring check (P04), with when its current failure began and when staff were last told.
 * App\Monitoring\Monitor keeps it.
 *
 * @property string $key
 * @property MonitorStatus $status
 * @property ?string $message
 * @property ?Carbon $failing_since
 * @property ?Carbon $alerted_at
 * @property ?Carbon $checked_at
 */
#[Fillable(['key', 'status', 'message', 'failing_since', 'alerted_at', 'checked_at'])]
class MonitorCheck extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MonitorStatus::class,
            'failing_since' => 'datetime',
            'alerted_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }
}
