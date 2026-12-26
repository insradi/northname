<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Asks whoever reads a mailbox whether email may be forwarded there (P62). Without this, anybody could have us fill a
 * stranger's mailbox.
 */
class ConfirmForwarding extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $address  The address whose email would come, with its domain in its own letters
     */
    public function __construct(public string $address, public string $link) {}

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
            ->subject(__('May we forward email from :address to you?', ['address' => $this->address]))
            ->line(__('A customer of :brand wants the email that comes to :address to go on to this mailbox. Nothing is forwarded until you say yes.', ['address' => $this->address]))
            ->action(__('Look and answer'), $this->link)
            ->line(__('If you don’t want it, say no on the same page or just leave it. Keep this email: with its button you can also stop the forwarding later.'));
    }
}
