<?php

namespace App\Models;

use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in a support request (P58): the customer's, our answer, or a note only staff see. The text is kept as it
 * was written and always shown as text, never as HTML.
 *
 * @property SupportMessageKind $kind
 * @property SupportChannel $channel
 * @property string $body
 * @property bool $unverified_sender
 * @property int $attachments_dropped
 * @property ?string $from_email
 * @property ?string $email_message_id
 * @property ?int $user_id
 * @property int $support_ticket_id
 * @property Carbon $created_at
 */
#[Fillable(['support_ticket_id', 'kind', 'channel', 'user_id', 'from_email', 'body', 'unverified_sender', 'attachments_dropped', 'email_message_id'])]
class SupportMessage extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SupportMessageKind::class,
            'channel' => SupportChannel::class,
            'unverified_sender' => 'boolean',
            'attachments_dropped' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SupportTicket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Whether the customer sees it: everything but staff's notes.
     */
    public function isForCustomer(): bool
    {
        return $this->kind !== SupportMessageKind::Note;
    }
}
