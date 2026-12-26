<?php

namespace App\Notifications;

use App\Models\Refund;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Account credit paid out to the customer's own bank account, at their request (P36).
 */
class CreditWithdrawn extends Notification implements ShouldQueue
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
            ->subject(__('We paid out :amount of your account credit', ['amount' => $amount]))
            ->line(__('As you asked, we have sent :amount from your account credit to your bank account.', ['amount' => $amount]))
            ->line(__('It should arrive within a few banking days. Your remaining balance is shown in your account.'))
            ->action(__('Your account'), route('account'));
    }
}
