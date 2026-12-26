<?php

namespace App\Notifications;

use App\Enums\MailPauseReason;
use App\Helpdesk\SupportEmails;
use App\MailForwarding\ForwardTexts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email forwarding has stopped for a mailbox or an address (P62), why, and what to do about it. To the account's owners
 * and technical members, once.
 */
class ForwardingPaused extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $address  The mailbox, or the address at the customer's domain when most of its mail is spam
     * @param  string|null  $detail  What the mailbox's mail server said
     */
    public function __construct(
        public string $domain,
        public string $address,
        public MailPauseReason $reason,
        public ?string $detail,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Email forwarding is paused: :address', ['address' => $this->address]))
            ->line(ForwardTexts::pauseReason($this->reason, $this->address));

        if ($this->detail !== null && $this->reason === MailPauseReason::Bounces) {
            $mail->line(__('The mailbox’s server said:'));

            foreach (SupportEmails::paragraphs($this->detail) as $paragraph) {
                $mail->line($paragraph);
            }
        }

        return $mail
            ->action(__('Open email forwarding'), route('account.domains.email', ['domain' => $this->domain]))
            ->line(__('Until then nothing goes there. If an address has no other mailbox, we ask its senders to try again later, which their mail servers do by themselves for some days.'));
    }
}
