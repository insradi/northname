<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Checks that a .fi or .ax holder's email works (P53, M68 § 3.4): the registry sends legal notices there.
 */
class VerifyHolderEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $link) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Please confirm the domain holder’s email address'))
            ->line(__('This address was given as the email of a domain holder. The registry sends legal notices about the domain here, so we check that it works.'))
            ->action(__('Confirm this email address'), $this->link)
            ->line(__('If you don’t know what this is about, you can ignore this email.'));
    }
}
