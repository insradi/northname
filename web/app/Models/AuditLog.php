<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only record of security-relevant events. Never store secrets or tokens in `context`.
 *
 * Only the retention run touches old entries (P57, App\Privacy\Rules): it shortens their addresses and removes those
 * past their time, by query, never through the model, which refuses both.
 */
#[Fillable(['event', 'user_id', 'actor_role', 'account_id', 'ip', 'user_agent', 'context'])]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Audit log entries are append-only.');
        });

        static::deleting(function (): never {
            throw new LogicException('Audit log entries are append-only.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
