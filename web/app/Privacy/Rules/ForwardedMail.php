<?php

namespace App\Privacy\Rules;

use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * Email forwarding (P62): the log of what became of messages, and the mailboxes of people who have nothing to do with us
 * any more: those no address goes to, and those of domains that have left.
 */
final class ForwardedMail implements RetentionRule
{
    public function key(): string
    {
        return 'forwarded_mail';
    }

    public function data(): string
    {
        return __('Email forwarding: who wrote to which address, when, and what became of the message; and mailboxes no longer forwarded to');
    }

    public function period(): string
    {
        return Period::days(config()->integer('northname.mail_forwarding.log_days'));
    }

    public function reason(): string
    {
        return __('So you can see what happened to your email, and to stop spam. We keep no copy of any message.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subDays(config()->integer('northname.mail_forwarding.log_days'));
        $left = Domain::query()->where('left_at', '<', $before)->select('id');

        return MailForwardEvent::query()->where('at', '<', $before)->delete()
            + MailAlias::query()->whereIn('domain_id', $left)->delete()
            + MailDestination::query()->whereDoesntHave('routes')->where('updated_at', '<', $before)->delete();
    }
}
