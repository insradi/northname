<?php

namespace App\MailForwarding;

use App\Enums\MailPauseReason;
use App\Enums\MailVerdict;
use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailRoute;
use App\Notifications\ForwardingPaused;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * What became of the messages to forwarded addresses (P62), as the service box tells it with its calls and the mail
 * provider afterwards: which address, from which domain, when and what happened. It is what customers see on the page, what
 * a day's limit is counted by, and how an address drowning in spam is noticed. Kept for a month (Rules\ForwardedMail).
 */
class ForwardLog
{
    /** The filter's and the servers' answers are cut to this. */
    private const DETAIL = 290;

    public function __construct(private readonly SecurityAlerts $people) {}

    /**
     * What the box tells. It may tell of one twice, when our answer to its last call got lost.
     *
     * @param  list<array{id: string, at: int, route?: ?string, recipient?: ?string, sender_domain?: ?string, verdict: string, detail?: ?string}>  $events
     */
    public function store(array $events): void
    {
        $marked = [];

        foreach ($events as $event) {
            $recipient = mb_strtolower((string) ($event['recipient'] ?? ''));
            $route = $this->route($event['route'] ?? null);
            // One refused at the door had no way yet: then the address it was for says whose it is.
            $alias = isset($event['route']) ? $route?->alias : $this->alias($recipient);
            $verdict = MailVerdict::tryFrom($event['verdict']);

            // The shop's own addresses have no log, and an address may have been removed meanwhile.
            if ($alias === null || $verdict === null) {
                continue;
            }

            $new = MailForwardEvent::query()->insertOrIgnore([
                'event_id' => $event['id'],
                'domain_id' => $alias->getAttribute('domain_id'),
                'mail_alias_id' => $alias->id,
                'mail_destination_id' => $route?->getAttribute('mail_destination_id'),
                'recipient' => Str::limit($recipient, 250, ''),
                'sender_domain' => Str::limit(mb_strtolower((string) ($event['sender_domain'] ?? '')), 250, ''),
                'verdict' => $verdict->value,
                'detail' => $this->detail($event['detail'] ?? null),
                // The box's clock may be a little ahead.
                'at' => CarbonImmutable::createFromTimestamp($event['at'])->min(now()),
            ]);

            if ($new === 1 && $verdict === MailVerdict::Marked) {
                $marked[$alias->id] = $alias;
            }
        }

        foreach ($marked as $alias) {
            $this->pauseIfMostlySpam($alias);
        }
    }

    /**
     * What came of a message after it had left, as the mail provider tells it (ForwardFeedback).
     */
    public function add(MailAlias $alias, MailDestination $mailbox, MailVerdict $verdict, ?string $detail): void
    {
        MailForwardEvent::create([
            'event_id' => 'feedback-'.Str::lower(Str::random(20)),
            'domain_id' => $alias->getAttribute('domain_id'),
            'mail_alias_id' => $alias->id,
            'mail_destination_id' => $mailbox->id,
            'recipient' => $alias->address(),
            'verdict' => $verdict,
            'detail' => $this->detail($detail),
            'at' => now(),
        ]);
    }

    /**
     * How many of the domain's messages went on today, which is what the day's limit counts. A day is a day in UTC.
     */
    public static function today(Domain $domain): int
    {
        return self::wentOnToday()->where('domain_id', $domain->id)->count();
    }

    /**
     * The same for all domains together, which has a limit of its own.
     */
    public static function allToday(): int
    {
        return self::wentOnToday()->count();
    }

    /**
     * @return Builder<MailForwardEvent>
     */
    private static function wentOnToday(): Builder
    {
        return MailForwardEvent::query()
            ->where('at', '>=', now()->startOfDay())
            ->whereIn('verdict', [MailVerdict::Forwarded->value, MailVerdict::Marked->value]);
    }

    /**
     * How many of each, as long as the log goes back.
     *
     * @return array<string, int> By verdict
     */
    public static function counts(Domain $domain): array
    {
        $counts = [];

        foreach (MailForwardEvent::query()->where('domain_id', $domain->id)->toBase()->selectRaw('verdict, count(*) as messages')->groupBy('verdict')->get() as $row) {
            $counts[(string) $row->verdict] = (int) $row->messages;
        }

        return $counts;
    }

    /**
     * @return Collection<int, MailForwardEvent>
     */
    public static function latest(Domain $domain): Collection
    {
        return MailForwardEvent::query()
            ->where('domain_id', $domain->id)
            ->with('destination')
            ->latest('at')
            ->latest('id')
            ->limit(config()->integer('northname.mail_forwarding.log_shown'))
            ->get();
    }

    private function route(?string $way): ?MailRoute
    {
        return preg_match('/^r(\d{1,18})$/D', (string) $way, $id) === 1 ? MailRoute::query()->with('alias')->find((int) $id[1]) : null;
    }

    private function alias(string $recipient): ?MailAlias
    {
        $domain = Domain::query()->where('name', Str::afterLast($recipient, '@'))->whereHas('mailAliases')->latest('id')->first();
        $name = Str::before(Str::beforeLast($recipient, '@'), '+');

        return $domain?->mailAliases()->where('local_part', $name)->first()
            ?? $domain?->mailAliases()->where('local_part', MailAlias::EVERY)->first();
    }

    private function detail(?string $detail): ?string
    {
        $detail = trim((string) preg_replace('/\s+/', ' ', mb_scrub((string) $detail)));

        return $detail === '' ? null : Str::limit($detail, self::DETAIL, '…');
    }

    /**
     * Spam that is forwarded counts against whoever sends it on: the mail provider would sooner or later refuse the shop's
     * own email. An address that gets little else is paused, usually one that takes every name.
     */
    private function pauseIfMostlySpam(MailAlias $alias): void
    {
        $since = fn (string ...$verdicts): int => MailForwardEvent::query()
            ->where('mail_alias_id', $alias->id)
            ->where('at', '>=', now()->subDay())
            ->whereIn('verdict', $verdicts)
            ->count();
        $spam = $since(MailVerdict::Marked->value);
        $all = $spam + $since(MailVerdict::Forwarded->value);

        if ($spam < config()->integer('northname.mail_forwarding.spam_to_pause') || $spam < $all * config()->float('northname.mail_forwarding.spam_share_to_pause')) {
            return;
        }

        $paused = MailAlias::query()->whereKey($alias->id)->whereNull('paused_at')->update(['paused_at' => now(), 'pause_reason' => MailPauseReason::Spam->value]);

        if ($paused === 0) {
            return;
        }

        $domain = $alias->domain()->firstOrFail();
        Audit::record('mail.alias_paused', null, ['domain' => $domain->name, 'address' => $alias->address(), 'reason' => MailPauseReason::Spam->value], $domain->account_id);
        Notification::send(
            $this->people->recipients($domain->account()->firstOrFail()),
            new ForwardingPaused($domain->name, $alias->address(), MailPauseReason::Spam, null),
        );
    }
}
