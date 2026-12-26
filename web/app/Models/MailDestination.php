<?php

namespace App\Models;

use App\Enums\MailPauseReason;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A mailbox an account's addresses are forwarded to (P62). It gets nothing until whoever reads it has said yes, and
 * nothing after they have said no (App\MailForwarding\Destinations).
 *
 * @property string $address Lower case
 * @property ?Carbon $asked_at When the confirmation link was last sent
 * @property ?Carbon $confirmed_at
 * @property ?Carbon $stopped_at Its owner said no
 * @property ?Carbon $paused_at
 * @property ?MailPauseReason $pause_reason
 * @property ?string $pause_detail What the mailbox's server said
 */
#[Fillable(['account_id', 'address', 'locale', 'asked_at', 'confirmed_at', 'stopped_at', 'paused_at', 'pause_reason', 'pause_detail'])]
class MailDestination extends Model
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
            'asked_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'stopped_at' => 'datetime',
            'paused_at' => 'datetime',
            'pause_reason' => MailPauseReason::class,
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
     * The addresses that go here.
     *
     * @return HasMany<MailRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(MailRoute::class);
    }

    public function takesMail(): bool
    {
        return $this->confirmed_at !== null && $this->stopped_at === null && $this->paused_at === null;
    }
}
