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
 * The receipt for an abuse report (P48), in the language the reporter used. A report of child sexual abuse material
 * also points to the police and the hotlines.
 */
class AbuseReportReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $reference,
        public string $domain,
        public AbuseCategory $category,
        public string $reviewBy,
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
        $message = (new MailMessage)
            ->subject(__('We received your abuse report :reference', ['reference' => $this->reference]))
            ->line(__('Thank you for your report about :domain (:category).', [
                'domain' => LocaleFormat::domain($this->domain),
                'category' => AbuseTexts::category($this->category),
            ]))
            ->line(__('Our staff will look at it by :date. If the domain breaks our rules or the law, we act on it. We never tell the domain holder who reported it.', [
                'date' => LocaleFormat::dateTime(CarbonImmutable::parse($this->reviewBy)),
            ]));

        if ($this->category === AbuseCategory::Csam) {
            $message->line(__('Please report the material to the police as well, or to a hotline: in Finland Nettivihje (:finland), elsewhere the hotline of your country (:international). Never send the images to anyone, us included.', [
                'finland' => config()->string('northname.abuse.csam_hotlines.fi'),
                'international' => config()->string('northname.abuse.csam_hotlines.international'),
            ]));
        }

        return $message->line(__('Your report number is :reference. We will email you when it is closed. To add something, reply to this email.', ['reference' => $this->reference]));
    }
}
