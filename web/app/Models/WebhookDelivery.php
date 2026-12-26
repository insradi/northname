<?php

namespace App\Models;

use App\Enums\WebhookDeliveryStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One event on its way to one webhook (P74), with how the last try went. App\Api\Webhooks\Deliveries sends it.
 *
 * @property int $id
 * @property string $uuid
 * @property int $webhook_endpoint_id
 * @property int $webhook_event_id
 * @property WebhookDeliveryStatus $status
 * @property int $attempts
 * @property ?Carbon $next_attempt_at
 * @property ?Carbon $last_attempt_at
 * @property ?int $response_status
 * @property ?string $problem
 * @property ?int $duration_ms
 * @property ?Carbon $delivered_at
 * @property ?Carbon $created_at
 */
#[Fillable([
    'webhook_endpoint_id', 'webhook_event_id', 'status', 'attempts', 'next_attempt_at', 'last_attempt_at', 'response_status',
    'problem', 'duration_ms', 'delivered_at',
])]
class WebhookDelivery extends Model
{
    use HasUuids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => WebhookDeliveryStatus::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'response_status' => 'integer',
            'duration_ms' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }

    /**
     * @return BelongsTo<WebhookEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(WebhookEvent::class, 'webhook_event_id');
    }
}
