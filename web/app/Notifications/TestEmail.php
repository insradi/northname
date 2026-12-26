<?php

namespace App\Notifications;

use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email staff send from Settings → Email to see delivery working (P44), in the language they pick, with the same
 * layout as every customer email. Sent at once, not queued, so the settings page can say what happened.
 */
class TestEmail extends Notification
{
    public function __construct(public string $sentBy, public string $environment) {}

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
            ->subject(__(':brand test email'))
            ->line(__('This is a test email from :brand (:environment), sent by :name on :date.', [
                'environment' => $this->environment,
                'name' => $this->sentBy,
                'date' => LocaleFormat::dateTime(CarbonImmutable::now()),
            ]))
            ->line(__('If you can read it, email delivery works. The message headers show whether SPF, DKIM and DMARC passed.'));
    }
}
