<?php

namespace App\Models;

use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use Database\Factories\RegistryOperationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One call to a registry backend, run by a queued job with retries (App\Registry\Pipeline). `request` is a
 * summary: never secrets. Create operations only through OperationQueue.
 *
 * @property RegistryBackend $backend
 * @property RegistryOperationType $type
 * @property RegistryOperationStatus $status
 * @property int $attempts
 */
#[Fillable([
    'idempotency_key', 'domain_id', 'order_item_id', 'backend', 'type', 'status', 'attempts', 'request', 'response',
    'error_code', 'error_message', 'available_at', 'started_at', 'finished_at',
])]
class RegistryOperation extends Model
{
    /** @use HasFactory<RegistryOperationFactory> */
    use HasFactory, HasUuids;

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
            'backend' => RegistryBackend::class,
            'type' => RegistryOperationType::class,
            'status' => RegistryOperationStatus::class,
            'attempts' => 'integer',
            'request' => 'array',
            'response' => 'array',
            'available_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * @return HasOne<AxTask, $this>
     */
    public function axTask(): HasOne
    {
        return $this->hasOne(AxTask::class);
    }
}
