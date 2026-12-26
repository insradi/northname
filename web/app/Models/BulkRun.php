<?php

namespace App\Models;

use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One thing done to many domains (P66): which ones, what, and how far it has come (App\Portfolio\BulkRuns).
 *
 * @property BulkAction $action
 * @property BulkRunStatus $status
 * @property array<string, mixed>|null $details
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 */
#[Fillable(['account_id', 'user_id', 'action', 'details', 'status', 'started_at', 'finished_at'])]
class BulkRun extends Model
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
            'action' => BulkAction::class,
            'status' => BulkRunStatus::class,
            'details' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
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
     * Who asked for it: it runs with this member's rights.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<BulkRunItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BulkRunItem::class)->orderBy('id');
    }
}
