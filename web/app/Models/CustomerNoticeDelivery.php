<?php

namespace App\Models;

use App\Enums\MailStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * That one mailbox of one account was told a notice (P56): the record the law wants, customer by customer. Somebody in several
 * accounts gets one email, and each account a record: `sameAs` is the one with the email.
 *
 * @property int $id
 * @property int $customer_notice_id
 * @property int $account_id
 * @property ?int $user_id Null for the holder of a domain who isn't in the account
 * @property ?string $email
 * @property string $locale
 * @property ?int $same_as_id
 * @property int $tries
 * @property ?Carbon $claimed_at
 * @property ?Carbon $next_try_at
 * @property ?Carbon $sent_at
 * @property ?int $mail_log_id
 * @property ?string $problem
 */
#[Fillable([
    'customer_notice_id', 'account_id', 'user_id', 'email', 'locale', 'same_as_id', 'tries', 'claimed_at', 'next_try_at', 'sent_at', 'mail_log_id',
    'problem',
])]
class CustomerNoticeDelivery extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tries' => 'integer',
            'claimed_at' => 'datetime',
            'next_try_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CustomerNotice, $this>
     */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(CustomerNotice::class, 'customer_notice_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<MailLog, $this>
     */
    public function mailLog(): BelongsTo
    {
        return $this->belongsTo(MailLog::class);
    }

    /**
     * @return BelongsTo<CustomerNoticeDelivery, $this>
     */
    public function sameAs(): BelongsTo
    {
        return $this->belongsTo(self::class, 'same_as_id');
    }

    /**
     * What became of the email, as the mail log has it: null while it hasn't left.
     */
    public function mailStatus(): ?MailStatus
    {
        return ($this->sameAs ?? $this)->mailLog?->status;
    }

    /**
     * Those trouble() has something to say about.
     *
     * @param  Builder<CustomerNoticeDelivery>  $deliveries
     * @return Builder<CustomerNoticeDelivery>
     */
    public static function troubled(Builder $deliveries): Builder
    {
        $bad = fn (Builder $delivery): Builder => $delivery
            ->where(fn (Builder $waiting) => $waiting->whereNull('sent_at')->whereNotNull('problem'))
            ->orWhereHas('mailLog', fn (Builder $log) => $log->whereIn('status', [MailStatus::Bounced->value, MailStatus::Complained->value]));

        return $deliveries->where(fn (Builder $delivery) => $delivery->where($bad)->orWhereHas('sameAs', $bad));
    }

    /**
     * What stands in the way of this mailbox having read it, or null.
     */
    public function trouble(): ?string
    {
        $email = $this->sameAs ?? $this;

        return match (true) {
            $email->mailStatus() === MailStatus::Bounced => 'The email came back',
            $email->mailStatus() === MailStatus::Complained => 'Marked as spam',
            $email->sent_at === null && $email->next_try_at === null => 'Given up: '.($email->problem ?? 'no reason was given'),
            $email->sent_at === null && $email->problem !== null => 'Tried '.$email->tries.' time(s): '.$email->problem,
            default => null,
        };
    }
}
