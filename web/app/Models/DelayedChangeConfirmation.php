<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One owner's confirmation of a delayed change, given from the link in their email (P49).
 */
#[Fillable(['delayed_change_id', 'user_id'])]
class DelayedChangeConfirmation extends Model
{
    /**
     * @return BelongsTo<DelayedChange, $this>
     */
    public function delayedChange(): BelongsTo
    {
        return $this->belongsTo(DelayedChange::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
