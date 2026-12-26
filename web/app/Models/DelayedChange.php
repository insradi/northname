<?php

namespace App\Models;

use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sensitive change held back by an account's change delay (P49). It goes ahead when its time comes, or sooner once
 * every owner has confirmed it from their email; any owner, or whoever asked for it, can cancel it until then.
 *
 * @property DelayedChangeKind $kind
 * @property DelayedChangeStatus $status
 */
#[Fillable([
    'account_id', 'domain_id', 'requested_by', 'kind', 'payload', 'status', 'effective_at', 'applied_at',
    'cancelled_at', 'cancelled_by', 'failure',
])]
class DelayedChange extends Model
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
            'kind' => DelayedChangeKind::class,
            'status' => DelayedChangeStatus::class,
            'payload' => 'array',
            'effective_at' => 'datetime',
            'applied_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return HasMany<DelayedChangeConfirmation, $this>
     */
    public function confirmations(): HasMany
    {
        return $this->hasMany(DelayedChangeConfirmation::class);
    }
}
