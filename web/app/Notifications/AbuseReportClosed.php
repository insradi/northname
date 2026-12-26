<?php

namespace App\Notifications;

use App\Enums\AbuseOutcome;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the reporter an abuse report is closed (P48), in general terms only.
 */
class AbuseReportClosed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $reference,
        public string $domain,
        public AbuseOutcome $outcome,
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
            ->subject(__('Your abuse report :reference is closed', ['reference' => $this->reference]))
            ->line(__('We have finished handling your report about :domain.', ['domain' => $domain]));

        $outcome = match ($this->outcome) {
            AbuseOutcome::DomainSuspended => __('We have suspended the domain.'),
            AbuseOutcome::ResolvedByHolder => __('The domain holder has put it right.'),
            AbuseOutcome::NoAbuseFound => __('We did not find anything that breaks our rules or the law.'),
            AbuseOutcome::NotOurDomain => __('The domain is not registered through :brand, so we can’t act on it. Please contact the registrar it is registered with.'),
            AbuseOutcome::Duplicate => __('It was handled together with an earlier report about the same thing.'),
            AbuseOutcome::Forwarded => __('We have passed it on to the authorities.'),
            AbuseOutcome::DataGiven => __('We have sent you the registration data the law allows us to give.'),
            AbuseOutcome::DataRefused => __('We could not give the data you asked for: the law does not allow it on the grounds given.'),
            AbuseOutcome::Other => null,
        };

        if ($outcome !== null) {
            $message->line($outcome);
        }

        return $message->line(__('Thank you for letting us know.'));
    }
}
