<?php

namespace App\Notifications;

use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To a person whose details everyone can now look up (P67), when they aren't in the account whose owner asked for it: we have
 * only the owner's word that they agree, and they can have it undone.
 */
class HolderMadePublic extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $domain) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = LocaleFormat::domain($this->domain);

        return (new MailMessage)
            ->subject(__('Everyone can see your details for :domain', ['domain' => $name]))
            ->line(__('You are the holder of :domain. Its public record (WHOIS) now shows your name, address, email address and phone number to everyone.', ['domain' => $name]))
            ->line(__('The customer of :brand who looks after the domain asked for this, and told us that you agree.'))
            ->line(__('If you don’t agree, write to us, and we hide your details again.'))
            ->action(__('Write to us'), route('support.create', ['locale' => app()->getLocale()]));
    }
}
