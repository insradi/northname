<?php

namespace App\Models;

use App\Enums\MailVerdict;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What became of one message to a forwarded address (P62): when, to which address, from which domain, and what happened.
 * Never who wrote or what. Kept for `northname.mail_forwarding.log_days`.
 *
 * @property string $recipient The address at the customer's domain
 * @property string $sender_domain
 * @property MailVerdict $verdict
 * @property ?string $detail
 * @property Carbon $at
 */
#[Fillable(['event_id', 'domain_id', 'mail_alias_id', 'mail_destination_id', 'recipient', 'sender_domain', 'verdict', 'detail', 'at'])]
class MailForwardEvent extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['verdict' => MailVerdict::class, 'at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<MailAlias, $this>
     */
    public function alias(): BelongsTo
    {
        return $this->belongsTo(MailAlias::class, 'mail_alias_id');
    }

    /**
     * The mailbox it went to, or would have gone to.
     *
     * @return BelongsTo<MailDestination, $this>
     */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(MailDestination::class, 'mail_destination_id');
    }
}
