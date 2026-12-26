<?php

namespace App\Models;

use App\Enums\MailPauseReason;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An address of a customer's domain that is forwarded to mailboxes elsewhere (P62). Made and changed through
 * App\MailForwarding\EmailForwards; the service box does the forwarding.
 *
 * @property string $local_part Before the @, lower case; "*" for every name without an address of its own
 * @property bool $enabled The customer's own switch
 * @property ?Carbon $paused_at
 * @property ?MailPauseReason $pause_reason
 */
#[Fillable(['domain_id', 'local_part', 'enabled', 'paused_at', 'pause_reason'])]
class MailAlias extends Model
{
    /** Every name of the domain without an address of its own. */
    public const EVERY = '*';

    /** As the database has it for a new row. */
    protected $attributes = ['enabled' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'paused_at' => 'datetime',
            'pause_reason' => MailPauseReason::class,
        ];
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return HasMany<MailRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(MailRoute::class)->orderBy('id');
    }

    /**
     * @return BelongsToMany<MailDestination, $this>
     */
    public function destinations(): BelongsToMany
    {
        return $this->belongsToMany(MailDestination::class, 'mail_routes')->orderBy('mail_routes.id');
    }

    public function isCatchAll(): bool
    {
        return $this->local_part === self::EVERY;
    }

    /**
     * The whole address in ASCII; "*@example.com" for every other name.
     */
    public function address(): string
    {
        return $this->local_part.'@'.$this->domain()->firstOrFail()->name;
    }
}
