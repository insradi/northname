<?php

namespace App\Notifications;

use App\Models\AccountRecovery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the customer when a request to remove their two-factor authentication is stopped (P49). Nothing was changed.
 */
class AccountRecoveryCancelled extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public AccountRecovery $recovery) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $customer = $this->recovery->user()->firstOrFail();

        return (new MailMessage)
            ->subject(__('The request to remove two-factor authentication was cancelled'))
            ->line(__('The request to remove two-factor authentication from :email was cancelled. Nothing was changed.', ['email' => $customer->email]))
            ->line(__('If you still can’t sign in, contact us.'));
    }
}
