<?php

namespace App\Mail;

use App\Enums\MailStatus;
use App\MailForwarding\Destinations;
use App\Models\MailLog;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Notifications\ConfirmForwarding;
use App\Support\Audit;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What becomes of the shop's own emails after they have left (P44): the mail log says so, and an address that refuses them
 * for good, or whose reader marks them as spam, is flagged as undeliverable and shown to staff. Told by Amazon SES
 * (Ses\SesFeedback), or by any other mail server with an email back to us (Inbound\ShopMail).
 */
class DeliveryFeedback
{
    public function __construct(private readonly Destinations $mailboxes) {}

    public function bounced(string $address, bool $permanent, string $detail, ?string $messageId): void
    {
        $log = $this->update($messageId, $address, MailStatus::Bounced, $detail);

        if (! $permanent) {
            return;
        }

        self::askedToForward($log)
            ? $this->mailboxes->questionBounced($address, $detail)
            : $this->flag($address, UndeliverableEmail::BOUNCE, $detail, $log);
    }

    public function complained(string $address, string $detail, ?string $messageId): void
    {
        $log = $this->update($messageId, $address, MailStatus::Complained, $detail);

        self::askedToForward($log)
            ? $this->mailboxes->questionUnwanted($address)
            : $this->flag($address, UndeliverableEmail::COMPLAINT, $detail, $log);
    }

    /**
     * Whether it was our question to a mailbox a customer wants to forward to (P62). What comes of that is for the
     * customer, who mostly mistyped it, and not for staff.
     */
    private static function askedToForward(?MailLog $log): bool
    {
        return $log?->getAttribute('notification') === ConfirmForwarding::class;
    }

    public function delivered(string $address, string $detail, ?string $messageId): void
    {
        // A bounce or complaint already recorded says more than "delivered".
        $this->update($messageId, $address, MailStatus::Delivered, $detail, onlyIf: MailStatus::Sent);
    }

    /**
     * Whether we have written to this address lately. An email that says something bounced is only believed then: anybody
     * can write one, and could have customers' addresses flagged.
     */
    public static function wroteTo(string $address): bool
    {
        return MailLog::query()
            ->where('recipient', 'like', '%'.addcslashes($address, '\\%_').'%')
            ->where('created_at', '>=', now()->subDays(14))
            ->whereNot('status', MailStatus::Held->value)
            ->exists();
    }

    public static function tellStaff(string $title, string $body): void
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()->warning()->title($title)->body(Str::limit($body, 400))->sendToDatabase($staff);
        }
    }

    /**
     * The log row of this message for this recipient: found by the message ID the outgoing mail server gave when it was
     * sent.
     */
    private function update(?string $messageId, string $address, MailStatus $status, string $feedback, ?MailStatus $onlyIf = null): ?MailLog
    {
        if ($messageId === null) {
            return null;
        }

        $log = MailLog::query()
            ->where('message_id', $messageId)
            ->where('recipient', 'like', '%'.$address.'%')
            ->latest('id')
            ->first();

        if ($log === null || ($onlyIf !== null && $log->status !== $onlyIf)) {
            return $log;
        }

        $log->update(['status' => $status, 'feedback' => Str::limit($feedback, 990, '…'), 'feedback_at' => now()]);

        return $log;
    }

    private function flag(string $address, string $reason, string $detail, ?MailLog $log): void
    {
        $new = DB::transaction(function () use ($address, $reason, $detail, $log): bool {
            $existing = UndeliverableEmail::query()->where('address', $address)->lockForUpdate()->first();
            $detail = Str::limit($detail, 990, '…');

            if ($existing === null) {
                UndeliverableEmail::create([
                    'address' => $address,
                    'reason' => $reason,
                    'detail' => $detail,
                    'mail_log_id' => $log?->id,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]);

                return true;
            }

            $reopened = ! $existing->isOpen();
            $existing->update([
                'reason' => $reason,
                'detail' => $detail,
                'mail_log_id' => $log->id ?? $existing->getAttribute('mail_log_id'),
                'last_seen_at' => now(),
                'cleared_at' => null,
                'cleared_by' => null,
            ]);

            return $reopened;
        });

        if (! $new) {
            return;
        }

        $customer = User::query()->where('email', $address)->first();
        $account = $customer?->accounts()->value('accounts.id');
        Audit::record('mail.undeliverable', null, ['address' => $address, 'reason' => $reason], is_numeric($account) ? (int) $account : null);

        self::tellStaff(
            $reason === UndeliverableEmail::COMPLAINT ? 'Somebody marked our email as spam' : 'An email address refuses our email',
            $address.($customer === null ? ', not a customer\'s sign-in address. ' : ", the sign-in address of {$customer->name}. ")
                .$detail.' — see Email → Undeliverable addresses.',
        );
    }
}
