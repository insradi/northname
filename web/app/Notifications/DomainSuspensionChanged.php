<?php

namespace App\Notifications;

use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A domain was suspended for abuse, or the suspension was lifted (P48). Sent to its owners and technical members and
 * to the holder.
 */
class DomainSuspensionChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $domain,
        public bool $suspended,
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
        $domain = LocaleFormat::domain($this->domain);

        if (! $this->suspended) {
            return (new MailMessage)
                ->subject(__('The suspension of :domain has been lifted', ['domain' => $domain]))
                ->line(__(':domain is no longer suspended. It comes back online as soon as the registry has updated it, usually within an hour.', ['domain' => $domain]));
        }

        return (new MailMessage)
            ->subject(__('Your domain :domain has been suspended', ['domain' => $domain]))
            ->line(__('We have suspended :domain because of a report of abuse. The domain and its email are offline until the matter is resolved, and it can’t be changed or moved meanwhile.', ['domain' => $domain]))
            ->line(__('It stays registered to you. To resolve the matter, reply to this email.'));
    }
}
