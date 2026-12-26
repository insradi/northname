<?php

namespace App\Notifications;

use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An invitation has come to something (P71): the credit is there. It goes to both sides, and neither hears who the other is.
 */
class InvitationRewarded extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  bool  $inviter  Whether this side sent the link, or came through it
     */
    public function __construct(
        public int $cents,
        public bool $inviter,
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
        $amount = LocaleFormat::money($this->cents);

        return (new MailMessage)
            ->subject(__('We added :amount to your account credit', ['amount' => $amount]))
            ->line($this->inviter
                ? __('Somebody you invited has become a customer. Thank you! :amount of credit is in your account.', ['amount' => $amount])
                : __('You came to us through an invitation, and your order counts. :amount of credit is in your account.', ['amount' => $amount]))
            ->line(__('It pays for your next order or renewal. We don’t pay it out.'))
            ->action(__('Your account'), route('account.credit'));
    }
}
