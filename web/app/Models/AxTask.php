<?php

namespace App\Models;

use App\Enums\AxTaskStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Manual work for the .ax registry (no API): done by staff at portal.whois.ax (P23).
 *
 * @property AxTaskStatus $status
 */
#[Fillable(['registry_operation_id', 'status', 'assigned_to', 'result', 'due_at', 'reminded_at', 'completed_at'])]
class AxTask extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AxTaskStatus::class,
            'result' => 'array',
            'due_at' => 'datetime',
            'reminded_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === AxTaskStatus::Open || $this->status === AxTaskStatus::InProgress;
    }

    /**
     * @return BelongsTo<RegistryOperation, $this>
     */
    public function registryOperation(): BelongsTo
    {
        return $this->belongsTo(RegistryOperation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
