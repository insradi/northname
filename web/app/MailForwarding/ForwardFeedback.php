<?php

namespace App\MailForwarding;

use App\Enums\MailPauseReason;
use App\Enums\MailVerdict;
use App\Mail\DeliveryFeedback;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailRoute;
use App\Settings\Groups\EmailSettings;
use Illuminate\Support\Str;

/**
 * What the mailboxes say to what was forwarded to them (P62): a bounce or a complaint, from the mail provider (Amazon SES
 * through SNS) or as an email back to the address it was sent from. That address, bounces+token@…, says which way the
 * message went. A mailbox that refuses for good, or whose reader marks our mail as spam, is paused.
 *
 * People see another address: forwarded@…, with the real sender's for the answers. Whoever writes to it all the same is
 * turned away at the door, because what they write isn't for us (BoxMail).
 */
class ForwardFeedback
{
    /** The way of the shop's own addresses (Settings → Email forwarding), which have no row of their own. */
    public const OWN = 'own';

    public function __construct(
        private readonly Destinations $destinations,
        private readonly ForwardLog $log,
    ) {}

    /**
     * The sender's address people see on a forwarded message.
     */
    public static function sender(): string
    {
        return config()->string('northname.mail_forwarding.sender').'@'.self::domain();
    }

    /**
     * Where bounces come back, before the token of the way is put in.
     */
    public static function bounces(): string
    {
        return config()->string('northname.mail_forwarding.bounces').'@'.self::domain();
    }

    /**
     * The token in the address a message was sent from; null when it wasn't a forwarded one.
     */
    public static function token(?string $sender): ?string
    {
        $name = preg_quote(config()->string('northname.mail_forwarding.bounces'), '/');

        return preg_match("/^<?{$name}\\+([a-z0-9]+)@/i", trim((string) $sender), $match) === 1 ? Str::lower($match[1]) : null;
    }

    /**
     * The same for a way by its name in the box's configuration (BoxMail): r12, or o1 for one of the shop's own.
     */
    public static function tokenOf(string $way): ?string
    {
        if (str_starts_with($way, 'o')) {
            return self::OWN;
        }

        $token = MailRoute::query()->whereKey((int) substr($way, 1))->value('token');

        return is_string($token) ? $token : null;
    }

    private static function domain(): string
    {
        return Str::lower(Str::afterLast(app(EmailSettings::class)->fromAddress(), '@'));
    }

    public function bounced(string $token, bool $permanent, string $detail): void
    {
        if ($token === self::OWN) {
            DeliveryFeedback::tellStaff('Mail to one of our own addresses bounced', 'A mailbox in Settings → Email forwarding → Your own addresses refused it: '.$detail);

            return;
        }

        [$alias, $destination] = $this->way($token);

        if ($alias === null || $destination === null) {
            return;
        }

        $this->log->add($alias, $destination, MailVerdict::Bounced, $detail);

        if ($permanent || $this->since($destination, MailVerdict::Bounced, 1) >= config()->integer('northname.mail_forwarding.bounces_to_pause')) {
            $this->destinations->pause($destination, MailPauseReason::Bounces, $detail);
        }
    }

    public function complained(string $token, string $detail): void
    {
        [$alias, $destination] = $this->way($token);

        if ($alias === null || $destination === null) {
            return;
        }

        $this->log->add($alias, $destination, MailVerdict::Complained, $detail);

        if ($this->since($destination, MailVerdict::Complained, 30) >= config()->integer('northname.mail_forwarding.complaints_to_pause')) {
            $this->destinations->pause($destination, MailPauseReason::Complaints, $detail);
        }
    }

    /**
     * @return array{0: ?MailAlias, 1: ?MailDestination}
     */
    private function way(string $token): array
    {
        $route = MailRoute::query()->where('token', $token)->with(['alias', 'destination'])->first();

        return [$route?->alias, $route?->destination];
    }

    /**
     * How often it happened with this mailbox in as many days, by whichever address.
     */
    private function since(MailDestination $destination, MailVerdict $verdict, int $days): int
    {
        return MailForwardEvent::query()
            ->where('mail_destination_id', $destination->id)
            ->where('verdict', $verdict->value)
            ->where('at', '>=', now()->subDays($days))
            ->count();
    }
}
