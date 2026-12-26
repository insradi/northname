<?php

namespace App\Notifications;

use App\Models\Refund;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Staff gave money back as account credit (P36). The customer can spend it on the next order, or ask for it to be
 * paid out to their bank.
 */
class RefundedToCredit extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Refund $refund) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $amount = LocaleFormat::money($this->refund->amount_cents);

        return (new MailMessage)
            ->subject(__('We added :amount to your account credit', ['amount' => $amount]))
            ->line(__('We have put :amount back into your account credit.', ['amount' => $amount]))
            ->line(__('You can use it on your next order, or ask us to pay it out to your bank account.'))
            ->action(__('Your account'), route('account'));
    }
}
