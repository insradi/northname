<?php

namespace App\Models;

use App\Enums\InvitationStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account that was opened through another one's invitation link (P71). What was promised then is kept with it, so that a change
 * in Settings never touches it. Neither side ever learns who the other is.
 *
 * @property int $id
 * @property int $inviter_account_id
 * @property int $invited_account_id
 * @property InvitationStatus $status
 * @property int $inviter_cents What is promised; once it is settled, what was given
 * @property int $invited_cents
 * @property int $least_order_cents
 * @property ?string $reason
 * @property ?string $detail
 * @property ?Carbon $settled_at
 * @property ?Carbon $created_at
 */
#[Fillable([
    'inviter_account_id', 'invited_account_id', 'status', 'inviter_cents', 'invited_cents', 'least_order_cents', 'order_id', 'reason', 'detail',
    'decided_by', 'settled_at',
])]
class Invitation extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvitationStatus::class,
            'inviter_cents' => 'integer',
            'invited_cents' => 'integer',
            'least_order_cents' => 'integer',
            'settled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'inviter_account_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function invited(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'invited_account_id');
    }

    /**
     * The order that counted.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
