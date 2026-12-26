<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One piece of work OVH is doing for a domain (P28): a registration, a transfer, a contact change. The operation
 * that asked for it waits until the task is done.
 *
 * @property string $domain
 * @property int $ovh_task_id
 * @property string $function
 * @property string $status
 * @property string|null $order_id
 * @property string|null $last_message
 * @property Carbon|null $finished_at
 */
#[Fillable([
    'registry_operation_id', 'domain', 'ovh_task_id', 'function', 'status', 'order_id', 'last_message',
    'checked_at', 'finished_at',
])]
class OvhTask extends Model
{
    /** OVH's own states. Anything else is still running. */
    public const DONE = 'done';

    public const ERROR = 'error';

    public const CANCELLED = 'cancelled';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ovh_task_id' => 'integer',
            'checked_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::DONE, self::ERROR, self::CANCELLED], true);
    }

    /**
     * @return BelongsTo<RegistryOperation, $this>
     */
    public function registryOperation(): BelongsTo
    {
        return $this->belongsTo(RegistryOperation::class);
    }
}
