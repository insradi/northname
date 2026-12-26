<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One way a message goes: from an address to one of its mailboxes (P62). Its token is part of the sender's address of
 * what is forwarded that way (bounces+token@…), so that a bounce or a complaint finds its way back here.
 *
 * @property string $token
 */
#[Fillable(['mail_alias_id', 'mail_destination_id'])]
class MailRoute extends Model
{
    protected static function booted(): void
    {
        static::creating(function (MailRoute $route): void {
            $route->setAttribute('token', Str::lower(Str::random(20)));
        });
    }

    /**
     * @return BelongsTo<MailAlias, $this>
     */
    public function alias(): BelongsTo
    {
        return $this->belongsTo(MailAlias::class, 'mail_alias_id');
    }

    /**
     * @return BelongsTo<MailDestination, $this>
     */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(MailDestination::class, 'mail_destination_id');
    }
}
