<?php

namespace App\Notifications;

use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Something the customer asked for could not be done at the registry. Sent in the customer's own language; the
 * reason itself is written by staff and goes out as they wrote it.
 */
class DomainRequestFailed extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $action  RegistryOperationType value
     */
    public function __construct(
        public string $domain,
        public string $action,
        public string $reason,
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

        return (new MailMessage)
            ->subject(__('We could not finish your request for :domain', ['domain' => $domain]))
            ->line(match ($this->action) {
                'register' => __('We could not register :domain.', ['domain' => $domain]),
                'renew' => __('We could not renew :domain.', ['domain' => $domain]),
                'transfer' => __('We could not transfer :domain to :brand.', ['domain' => $domain]),
                default => __('We could not make the change you asked for to :domain.', ['domain' => $domain]),
            })
            ->line(__('Reason: :reason', ['reason' => $this->reason]))
            ->line(in_array($this->action, ['register', 'renew', 'transfer'], true)
                ? __('You have not lost anything you paid: we will get in touch about what happens next.')
                : __('We will get in touch about what happens next.'));
    }
}
