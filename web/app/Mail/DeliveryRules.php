<?php

namespace App\Mail;

use App\Demo\Demo;
use App\Monitoring\MonitoringAlert;
use App\Notices\NoticeCopy;
use App\Notifications\TestEmail;
use App\Settings\Groups\EmailSettings;

/**
 * Who may get email here (P44). Staging holds copies of real-looking customers and would otherwise email them for
 * real, so there email only goes to Settings → Email → "Deliver only to"; everything else is kept in the mail log as
 * held. Production delivers to everyone unless that list is filled in. A test email staff send from the settings page
 * goes to the address they typed, wherever it is, and so do monitoring alerts (P04), which only ever go to the
 * addresses owners put in Settings → Email → "Monitoring alerts to", and the copy of a notice whoever wrote it sends themselves
 * (P56). The addresses a mail provider has for trying things out (`northname.mail.simulators`) may always be written to: nobody
 * reads there. In a demo nothing is held, because nothing leaves (P76).
 */
final class DeliveryRules
{
    /** Notifications that only go to addresses staff typed themselves, or to their own. */
    private const UNRESTRICTED = [TestEmail::class, MonitoringAlert::class, NoticeCopy::class];

    public function __construct(private readonly EmailSettings $settings) {}

    public function restricted(): bool
    {
        return app()->environment((array) config('northname.mail.restricted_environments'))
            || $this->settings->deliverOnlyTo() !== [];
    }

    /**
     * @param  list<string>  $recipients
     */
    public function allows(array $recipients, ?string $notification): bool
    {
        if (Demo::on() || in_array($notification, self::UNRESTRICTED, true) || ! $this->restricted()) {
            return true;
        }

        $allowed = [
            ...$this->settings->deliverOnlyTo(),
            ...array_map(fn (mixed $domain): string => is_string($domain) ? '@'.$domain : '', config()->array('northname.mail.simulators')),
        ];

        foreach ($recipients as $recipient) {
            $address = mb_strtolower($recipient);
            $domain = '@'.substr(strrchr($address, '@') ?: '@', 1);

            if (! in_array($address, $allowed, true) && ! in_array($domain, $allowed, true)) {
                return false;
            }
        }

        return $recipients !== [];
    }
}
