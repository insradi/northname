<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class NewSignIn extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $ip, public string $userAgent) {}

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
            ->subject(__('New sign-in to your :brand account'))
            ->line(__('Your account was just signed in to from a new IP address.'))
            ->line(__('IP address: :ip', ['ip' => $this->ip]))
            ->line(__('Device: :agent', ['agent' => Str::limit($this->userAgent, 120)]))
            ->line(__('If this was not you, reset your password now and turn on two-factor authentication.'));
    }
}
