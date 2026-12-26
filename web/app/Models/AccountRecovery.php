<?php

namespace App\Models;

use App\Enums\AccountRecoveryStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff-guided removal of a customer's two-factor authentication after they lost it (P49): opened after identity
 * checks, announced to every email on the customer's accounts, and completed only once the waiting period is over.
 *
 * @property AccountRecoveryStatus $status
 */
#[Fillable([
    'user_id', 'opened_by', 'identity_checks', 'notes', 'status', 'completes_at', 'completed_at', 'completed_by',
    'cancelled_at', 'cancelled_by', 'cancel_reason',
])]
class AccountRecovery extends Model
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
            'status' => AccountRecoveryStatus::class,
            'identity_checks' => 'array',
            'completes_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * The customer whose second factor is being removed.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
