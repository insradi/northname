<?php

namespace App\Notifications;

use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A domain the customer ordered is now in place. Sent in the customer's own language.
 */
class DomainReady extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $action  RegistryOperationType value: register, renew, restore or transfer
     * @param  string|null  $expiresAt  Date the registry gave (Y-m-d)
     */
    public function __construct(
        public string $domain,
        public string $action,
        public ?string $expiresAt = null,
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

        $message = (new MailMessage)
            ->subject(match ($this->action) {
                'renew' => __('Your domain :domain has been renewed', ['domain' => $domain]),
                'restore' => __('Your domain :domain has been restored', ['domain' => $domain]),
                'transfer' => __('Your domain :domain has moved to :brand', ['domain' => $domain]),
                default => __('Your domain :domain is registered', ['domain' => $domain]),
            })
            ->line(match ($this->action) {
                'renew' => __(':domain has been renewed.', ['domain' => $domain]),
                'restore' => __(':domain has been restored and renewed for a year.', ['domain' => $domain]),
                'transfer' => __(':domain is now with :brand.', ['domain' => $domain]),
                default => __(':domain has been registered for you.', ['domain' => $domain]),
            });

        if ($this->expiresAt !== null) {
            $message->line(__('It is paid until :date.', ['date' => LocaleFormat::date(CarbonImmutable::parse($this->expiresAt))]));
        }

        return $message->line(__('You can see the domain in your :brand account.'));
    }
}
