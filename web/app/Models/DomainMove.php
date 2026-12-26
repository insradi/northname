<?php

namespace App\Models;

use App\Enums\DomainMoveStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Domains one account gives to another (P66, App\Portfolio\DomainMoves). The registry has no part in it; only a new holder,
 * if the receiver names one, is a change there (HolderChange).
 *
 * @property DomainMoveStatus $status
 * @property ?string $to_email Lower case; gone once the person's data is
 * @property bool $with_mail
 * @property ?bool $new_holder
 * @property array<string, string>|null $agreements
 * @property ?Carbon $offered_at
 * @property ?Carbon $expires_at
 * @property ?Carbon $ended_at
 * @property ?Carbon $keys_told_at
 */
#[Fillable([
    'from_account_id', 'to_account_id', 'started_by', 'answered_by', 'to_email', 'with_mail', 'new_holder', 'agreements',
    'status', 'offered_at', 'expires_at', 'ended_at', 'keys_told_at',
])]
class DomainMove extends Model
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
            'status' => DomainMoveStatus::class,
            'with_mail' => 'boolean',
            'new_holder' => 'boolean',
            'agreements' => 'array',
            'offered_at' => 'datetime',
            'expires_at' => 'datetime',
            'ended_at' => 'datetime',
            'keys_told_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * @return HasMany<DomainMoveItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(DomainMoveItem::class)->orderBy('domain_name');
    }

    /**
     * The changes of holder it brought.
     *
     * @return HasMany<HolderChange, $this>
     */
    public function holderChanges(): HasMany
    {
        return $this->hasMany(HolderChange::class);
    }
}
