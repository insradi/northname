<?php

namespace App\Mail\Inbound;

use App\Abuse\AbuseMailbox;
use App\Helpdesk\Inbound\SupportMailbox;
use App\Mail\DeliveryFeedback;
use App\MailForwarding\ForwardFeedback;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Mail to the shop's own addresses (P62), as the service box hands it over: a bounce of something we sent or forwarded,
 * whichever address it came back to; a report of abuse; anything else is for support. The box keeps each message until
 * this has dealt with it, so one may come twice.
 */
class ShopMail
{
    public const BOUNCE = 'bounce';

    public const IGNORED = 'ignored';

    public const DUPLICATE = 'duplicate';

    public function __construct(
        private readonly SupportMailbox $support,
        private readonly AbuseMailbox $abuse,
        private readonly DeliveryFeedback $feedback,
        private readonly ForwardFeedback $forwards,
    ) {}

    /**
     * @param  bool  $authentic  The sender's address is really theirs (SPF, DKIM, DMARC), as the box found
     * @param  bool  $spam  It looks like spam, though not clearly enough to refuse it
     * @param  string|null  $route  The way of a forwarded message this is a bounce of, when the box could tell
     * @return string What was done with it
     */
    public function receive(string $raw, string $recipient, bool $authentic, bool $spam = false, ?string $route = null): string
    {
        $seen = 'shop-mail:'.hash('sha256', $recipient."\n".$raw);

        if (Cache::has($seen)) {
            return self::DUPLICATE;
        }

        $done = $this->handle($raw, mb_strtolower(trim($recipient)), $authentic, $spam, $route);
        // Longer than the box would try again.
        Cache::put($seen, true, now()->addDays(3));

        return $done;
    }

    private function handle(string $raw, string $recipient, bool $authentic, bool $spam, ?string $route): string
    {
        $report = DeliveryReport::parse($raw);

        if ($report !== null) {
            $this->bounced($report, $recipient, $route);

            return self::BOUNCE;
        }

        return match (Str::before(Str::beforeLast($recipient, '@'), '+')) {
            // Only machines write here: it is in no message people read.
            config()->string('northname.mail_forwarding.bounces') => self::IGNORED,
            'abuse' => $this->abuse->receive($raw, $recipient, $authentic, $spam),
            default => $this->support->receive($raw, $recipient, $authentic, $spam),
        };
    }

    private function bounced(DeliveryReport $report, string $recipient, ?string $route): void
    {
        $token = $route === null ? ForwardFeedback::token($recipient) : ForwardFeedback::tokenOf($route);

        foreach ($report->failures as $failure) {
            if ($token !== null) {
                $this->forwards->bounced($token, $failure['permanent'], $failure['detail']);
            } elseif (DeliveryFeedback::wroteTo($failure['address'])) {
                $this->feedback->bounced($failure['address'], $failure['permanent'], $failure['detail'], $report->messageId);
            }
        }
    }
}
