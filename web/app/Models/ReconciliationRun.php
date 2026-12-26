<?php

namespace App\Models;

use App\Enums\PaymentGateway;
use App\Enums\ReconciliationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One day's comparison between a gateway's own records and `payments` (P36).
 *
 * @property PaymentGateway $gateway
 * @property ReconciliationStatus $status
 * @property Carbon $for_date
 * @property array<int, array<string, mixed>>|null $differences
 * @property int $gateway_count
 * @property int $gateway_cents
 * @property int $recorded_count
 * @property int $recorded_cents
 */
#[Fillable([
    'gateway', 'for_date', 'status', 'gateway_count', 'gateway_cents', 'recorded_count', 'recorded_cents',
    'differences', 'message',
])]
class ReconciliationRun extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gateway' => PaymentGateway::class,
            'status' => ReconciliationStatus::class,
            'for_date' => 'date',
            'differences' => 'array',
            'gateway_count' => 'integer',
            'gateway_cents' => 'integer',
            'recorded_count' => 'integer',
            'recorded_cents' => 'integer',
        ];
    }
}
