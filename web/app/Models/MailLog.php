<?php

namespace App\Models;

use App\Enums\MailStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One email Northname sent, held or failed to send (P44), written by App\Mail\MailRecorder. What the provider says
 * afterwards (delivered, bounced, complained) arrives later through App\Mail\Ses\SesFeedback.
 *
 * @property MailStatus $status
 * @property string $recipient
 * @property string $subject
 * @property ?string $notification
 * @property ?string $mailer
 * @property ?string $locale
 * @property ?string $message_id
 * @property ?string $error
 * @property ?string $feedback
 * @property ?Carbon $sent_at
 * @property ?Carbon $feedback_at
 */
#[Fillable(['user_id', 'recipient', 'subject', 'notification', 'status', 'mailer', 'locale', 'message_id', 'error', 'feedback', 'feedback_at', 'sent_at'])]
class MailLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MailStatus::class,
            'sent_at' => 'datetime',
            'feedback_at' => 'datetime',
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

    /**
     * The notification's short name, as staff read it: "DomainReady" rather than the whole class.
     */
    public function template(): string
    {
        return $this->notification === null ? '-' : class_basename($this->notification);
    }
}
