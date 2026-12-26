<?php

namespace App\Notifications;

use App\Enums\AbuseCategory;
use App\Support\AbuseTexts;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Asks the people behind a domain to put right the abuse it was reported for (P48), before Northname suspends it. It
 * never says who reported it.
 */
class AbuseReportedToHolder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $domain,
        public AbuseCategory $category,
        public string $replyBy,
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
            ->subject(__('Abuse reported for your domain :domain', ['domain' => $domain]))
            ->line(__('We have received a report that :domain is used for :category.', [
                'domain' => $domain,
                'category' => mb_strtolower(AbuseTexts::category($this->category)),
            ]))
            ->line(__('Please look into it and put it right, then reply to this email by :date to tell us what you did.', [
                'date' => LocaleFormat::dateTime(CarbonImmutable::parse($this->replyBy)),
            ]))
            ->line(__('If the abuse goes on, we will suspend the domain, which takes it and its email offline until the matter is resolved.'));
    }
}
