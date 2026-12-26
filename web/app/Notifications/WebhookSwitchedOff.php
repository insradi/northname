<?php

namespace App\Notifications;

use App\Privacy\Period;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A webhook got nothing through for days, so we stopped trying (P74): to the account's owners and technical members, and whoever
 * set it up.
 */
class WebhookSwitchedOff extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $webhook,
        public string $host,
        public string $account,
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
        return (new MailMessage)
            ->subject(__('Your webhook at :host is switched off', ['host' => $this->host]))
            ->line(__('We couldn’t tell :host anything about :account for :period, so we have stopped trying.', [
                'host' => $this->host,
                'account' => $this->account,
                'period' => Period::days(config()->integer('northname.webhooks.switch_off_after_days')),
            ]))
            ->line(__('Its page shows what went wrong. Once your server answers again, switch the webhook on there, and send again what it has missed.'))
            ->action(__('See the webhook'), route('account.webhooks.show', ['webhook' => $this->webhook]));
    }
}
