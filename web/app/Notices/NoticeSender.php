<?php

namespace App\Notices;

use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\CustomerNoticeStatus;
use App\Enums\MailStatus;
use App\Jobs\SendCustomerNotices;
use App\Mail\MailRecorder;
use App\Models\Account;
use App\Models\CustomerNotice;
use App\Models\CustomerNoticeDelivery;
use App\Models\Domain;
use App\Models\MailLog;
use App\Models\User;
use App\Node\Sleeper;
use App\Notifications\CustomerNoticeEmail;
use App\Support\Audit;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification as AdminNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Gets a notice to everybody it is for, once (P56). An owner starts it; from then on `notices:send` goes on every minute until
 * nobody is left, a stretch at a time and at a pace the mail server takes.
 *
 * First each account gets its records, one for each mailbox, and only then an email leaves. A job that dies, a mail server that
 * doesn't answer or a second worker can't make it two: a record is claimed before its email is made, and what was claimed when a
 * job died is looked up in the mail log. Where the text is about a day to come, accounts opened until then hear of it as well.
 */
final class NoticeSender
{
    /** Minutes before an email the mail server didn't take is tried again. After the last of them it is given up. */
    private const AGAIN = [5, 30, 120, 720];

    /** An email claimed so long ago was in the hands of a job that has died. */
    private const DEAD_MINUTES = 10;

    private const LONGEST_SUBJECT = 150;

    public function __construct(private readonly Sleeper $sleeper) {}

    /**
     * What has to be put right before it can leave.
     *
     * @return list<string>
     */
    public static function problems(CustomerNotice $notice): array
    {
        $problems = [];

        foreach (Locales::codes() as $locale) {
            array_push($problems, ...self::problemsOf($notice, $locale));
        }

        $day = $notice->takes_effect_on;

        if ($day === null && $notice->kind->needsDate()) {
            $problems[] = 'It has to say on which day it takes effect.';
        } elseif ($day !== null && ! $day->isFuture()) {
            $problems[] = 'The day it takes effect ('.$day->toDateString().') isn’t ahead any more.';
        }

        if ($notice->audience === CustomerNoticeAudience::Site) {
            return $notice->shown_until?->isFuture() === true ? $problems : [...$problems, 'Say until when it stands on the site: nobody gets it by email.'];
        }

        $unknown = $notice->audience === CustomerNoticeAudience::Listed
            ? array_values(array_diff($notice->domains ?? [], Domain::query()->whereIn('name', $notice->domains ?? [])->pluck('name')->all()))
            : [];

        if ($unknown !== []) {
            $problems[] = 'Not a domain in an account here: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? '…' : '').'.';
        }

        if (Audience::waiting($notice)->doesntExist()) {
            $problems[] = 'There is no account it would go to.';
        }

        return $problems;
    }

    /**
     * Why it leaves later than customers were promised, or null when it is in time.
     */
    public static function late(CustomerNotice $notice): ?string
    {
        $least = $notice->kind->leastDays();
        $day = $notice->takes_effect_on;

        if ($least === null || $day === null) {
            return null;
        }

        $days = (int) CarbonImmutable::now('UTC')->startOfDay()->diffInDays(CarbonImmutable::parse($day->toDateString(), 'UTC'));

        return $days >= $least ? null : "Customers have to hear of this at least {$least} days before"
            .($notice->kind === CustomerNoticeKind::Closing ? ', by law for a .fi or .ax registrar and as our terms promise' : ', as our terms promise')
            .". From today it is {$days}.";
    }

    /**
     * An owner has read it and lets it go.
     *
     * @throws NoticeProblem
     */
    public function send(CustomerNotice $notice, User $by, bool $lateAllTheSame = false): void
    {
        DB::transaction(function () use ($notice, $by, $lateAllTheSame): void {
            $fresh = CustomerNotice::query()->lockForUpdate()->findOrFail($notice->id);

            if (! $fresh->isDraft()) {
                throw new NoticeProblem('It has been sent already.');
            }

            $problems = self::problems($fresh);
            $late = self::late($fresh);

            if ($problems !== [] || ($late !== null && ! $lateAllTheSame)) {
                throw new NoticeProblem(implode(' ', $problems === [] ? [(string) $late] : $problems));
            }

            // One that only stands on the site is sent by standing there.
            $site = $fresh->audience === CustomerNoticeAudience::Site;
            $fresh->update([
                'status' => $site ? CustomerNoticeStatus::Sent : CustomerNoticeStatus::Sending,
                'sent_by' => $by->id,
                'started_at' => now(),
                'finished_at' => $site ? now() : null,
            ]);

            Audit::record('notice.sent', $by, self::name($fresh) + ['kind' => $fresh->kind->value, 'audience' => $fresh->audience->value, 'late' => $late !== null]);
        });

        $notice->refresh();
        SiteNotices::forget();
        SendCustomerNotices::dispatch();
    }

    /**
     * No more emails leave. Whoever has one keeps it.
     *
     * @throws NoticeProblem
     */
    public function stop(CustomerNotice $notice, User $by): void
    {
        $stopped = $notice->canBeStopped() ? CustomerNotice::query()->whereKey($notice->id)
            ->whereIn('status', [CustomerNoticeStatus::Sending->value, CustomerNoticeStatus::Sent->value])
            ->update(['status' => CustomerNoticeStatus::Stopped->value]) : 0;

        if ($stopped === 0) {
            throw new NoticeProblem('It isn’t being sent.');
        }

        Audit::record('notice.stopped', $by, self::name($notice) + ['told' => $this->told($notice)]);
        $notice->refresh();
    }

    /**
     * @throws NoticeProblem
     */
    public function goOn(CustomerNotice $notice, User $by): void
    {
        $going = CustomerNotice::query()->whereKey($notice->id)
            ->where('status', CustomerNoticeStatus::Stopped->value)
            ->update(['status' => CustomerNoticeStatus::Sending->value, 'finished_at' => null]);

        if ($going === 0) {
            throw new NoticeProblem('It wasn’t stopped.');
        }

        Audit::record('notice.continued', $by, self::name($notice));
        $notice->refresh();
        SendCustomerNotices::dispatch();
    }

    /**
     * Whether it stands on every page of the site, and until when. Null takes it off.
     */
    public function showUntil(CustomerNotice $notice, ?CarbonInterface $until, User $by): void
    {
        $notice->update(['shown_until' => $until]);
        SiteNotices::forget();
        Audit::record($until === null ? 'notice.taken_off_site' : 'notice.put_on_site', $by, self::name($notice) + ['until' => $until?->toIso8601String()]);
    }

    /**
     * How many accounts have been told, or are about to be.
     */
    public function told(CustomerNotice $notice): int
    {
        return $notice->deliveries()->distinct()->count('account_id');
    }

    public static function hasWork(): bool
    {
        return self::atWork()->get()->contains(fn (CustomerNotice $notice): bool => $notice->status === CustomerNoticeStatus::Sending
            || self::pending($notice)->exists()
            || Audience::waiting($notice)->exists());
    }

    /**
     * One stretch of work (App\Jobs\SendCustomerNotices). Returns how many emails left.
     */
    public function run(): int
    {
        $stop = now()->addSeconds(config()->integer('northname.notices.run_seconds'));
        $sent = 0;

        foreach (self::atWork()->orderBy('id')->get() as $notice) {
            $sent += $this->workOn($notice, $stop);

            if (now()->gte($stop)) {
                break;
            }
        }

        return $sent;
    }

    /**
     * Those that still go out, and those that accounts opened before the day have to hear of.
     *
     * @return Builder<CustomerNotice>
     */
    private static function atWork(): Builder
    {
        return CustomerNotice::query()->where(fn (Builder $notice) => $notice
            ->where('status', CustomerNoticeStatus::Sending->value)
            ->orWhere(fn (Builder $open) => $open
                ->where('status', CustomerNoticeStatus::Sent->value)
                ->where('takes_effect_on', '>', now()->toDateString())
                ->whereIn('kind', self::values(CustomerNoticeKind::cases(), fn (CustomerNoticeKind $kind): bool => $kind->reachesLaterAccounts()))
                ->whereIn('audience', self::values(CustomerNoticeAudience::cases(), fn (CustomerNoticeAudience $audience): bool => $audience->isOpen()))));
    }

    /**
     * Emails that are still to leave.
     *
     * @return HasMany<CustomerNoticeDelivery, CustomerNotice>
     */
    private static function pending(CustomerNotice $notice): HasMany
    {
        return $notice->deliveries()->whereNull('sent_at')->whereNull('same_as_id')->whereNotNull('next_try_at');
    }

    private function workOn(CustomerNotice $notice, CarbonInterface $stop): int
    {
        $this->pickUp($notice);
        $pause = intdiv(60000, max(1, config()->integer('northname.notices.per_minute')));
        $sent = 0;

        do {
            // Somebody may have stopped it since the last one.
            if ($notice->refresh()->status === CustomerNoticeStatus::Stopped) {
                break;
            }

            $next = self::pending($notice)->whereNull('claimed_at')->where('next_try_at', '<=', now())->orderBy('id')->first();

            if ($next === null) {
                if ($this->gather($notice) > 0) {
                    continue;
                }

                $this->finish($notice);

                break;
            }

            if (! $this->deliver($notice, $next)) {
                // Most likely the mail server is in trouble. The next stretch, in a minute, starts with somebody else.
                break;
            }

            $sent++;
            $this->sleeper->sleep($pause);
        } while (now()->lt($stop));

        return $sent;
    }

    /**
     * The records of the next hundred accounts or so. Whoever is in several of them gets one email.
     */
    private function gather(CustomerNotice $notice): int
    {
        $made = 0;

        foreach (Audience::waiting($notice)->lazyById(100, 'accounts.id', 'id') as $account) {
            $made += DB::transaction(fn (): int => $this->record($notice, $account));

            if ($made >= 100) {
                break;
            }
        }

        return $made;
    }

    private function record(CustomerNotice $notice, Account $account): int
    {
        $people = Audience::in($account, $notice);

        foreach ($people as $person) {
            $first = $notice->deliveries()->where('email', $person['email'])->whereNull('same_as_id')->first();

            $notice->deliveries()->create([
                'account_id' => $account->id,
                'user_id' => $person['user']?->id,
                'email' => $person['email'],
                'locale' => $person['locale'],
                'same_as_id' => $first?->id,
                'next_try_at' => $first === null ? now() : null,
            ]);
        }

        if ($people !== []) {
            Audit::record('notice.account_told', null, self::name($notice) + ['mailboxes' => count($people)], $account->id);
        }

        return count($people);
    }

    /**
     * One email. Returns whether the mail server took it.
     */
    private function deliver(CustomerNotice $notice, CustomerNoticeDelivery $delivery): bool
    {
        $claimed = CustomerNoticeDelivery::query()->whereKey($delivery->id)->whereNull('sent_at')->whereNull('claimed_at')
            ->update(['claimed_at' => now(), 'tries' => DB::raw('tries + 1')]);

        if ($claimed === 0) {
            return true;
        }

        $before = (int) MailLog::query()->max('id');

        try {
            Notification::route('mail', $delivery->email)->notifyNow((new CustomerNoticeEmail($notice, $delivery))->locale($delivery->locale));
        } catch (Throwable $error) {
            $delivery->refresh();
            $wait = self::AGAIN[$delivery->tries - 1] ?? null;
            $delivery->update([
                'claimed_at' => null,
                'next_try_at' => $wait === null ? null : now()->addMinutes($wait),
                'problem' => Str::limit(MailRecorder::safeError($error), 490, '…'),
            ]);

            return false;
        }

        $this->left($delivery, $this->logOf($delivery)->where('id', '>', $before)->latest('id')->first());

        return true;
    }

    /**
     * What a job that died had in its hands: the mail log says whether the email had left.
     */
    private function pickUp(CustomerNotice $notice): void
    {
        $abandoned = $notice->deliveries()->whereNull('sent_at')->where('claimed_at', '<', now()->subMinutes(self::DEAD_MINUTES))->get();

        foreach ($abandoned as $delivery) {
            $log = $this->logOf($delivery)
                ->where('created_at', '>=', $delivery->claimed_at)
                ->where('status', '!=', MailStatus::Failed->value)
                ->where('subject', Str::limit($notice->text($delivery->locale)->subject, 250, '…'))
                ->first();

            $log === null ? $delivery->update(['claimed_at' => null]) : $this->left($delivery, $log);
        }
    }

    /**
     * @return Builder<MailLog>
     */
    private function logOf(CustomerNoticeDelivery $delivery): Builder
    {
        return MailLog::query()->where('recipient', $delivery->email)->where('notification', CustomerNoticeEmail::class);
    }

    private function left(CustomerNoticeDelivery $delivery, ?MailLog $log): void
    {
        $delivery->refresh()->update(['sent_at' => now(), 'claimed_at' => null, 'next_try_at' => null, 'problem' => null, 'mail_log_id' => $log?->id]);
    }

    /**
     * Everybody there is has it, unless an email waits to be tried again.
     */
    private function finish(CustomerNotice $notice): void
    {
        if ($notice->status !== CustomerNoticeStatus::Sending || self::pending($notice)->exists()) {
            return;
        }

        $notice->update(['status' => CustomerNoticeStatus::Sent, 'finished_at' => now()]);
        $told = $this->told($notice);
        $silent = Audience::unreachable($notice)->count();
        Audit::record('notice.finished', null, self::name($notice) + ['accounts' => $told, 'not_reachable' => $silent]);

        $sender = $notice->sender;

        if ($sender !== null) {
            AdminNotification::make()
                ->success()
                ->title('Your notice has gone out')
                ->body("“{$notice->title()}” went to {$told} account(s).".match ($silent) {
                    0 => '',
                    1 => ' One more has nobody we can write to: Support → Notices says which.',
                    default => " {$silent} more have nobody we can write to: Support → Notices says which.",
                })
                ->sendToDatabase($sender);
        }
    }

    /**
     * @return list<string>
     */
    private static function problemsOf(CustomerNotice $notice, string $locale): array
    {
        $language = Locales::englishName($locale);
        $subject = trim((string) ($notice->texts[$locale]['subject'] ?? ''));
        $body = trim((string) ($notice->texts[$locale]['body'] ?? ''));

        if ($subject === '' || $body === '') {
            return ["The {$language} ".($subject === '' ? 'subject' : 'text').' is missing.'];
        }

        $problems = [];
        $unfilled = UsualTexts::unfilled($subject."\n".$body);

        if ($unfilled !== []) {
            $problems[] = "Still to be filled in, or taken out, in {$language}: ".implode(', ', array_map(fn (string $mark): string => Str::limit($mark, 60), $unfilled)).'.';
        }

        if (mb_strlen($notice->text($locale)->subject) > self::LONGEST_SUBJECT) {
            $problems[] = "The {$language} subject is longer than ".self::LONGEST_SUBJECT.' characters.';
        }

        if ($notice->takes_effect_on !== null && ! str_contains($subject.$body, ':date')) {
            $problems[] = "The {$language} text doesn’t name the day. Write :date where it belongs.";
        }

        try {
            $notice->text($locale)->html();
        } catch (Throwable $error) {
            $problems[] = "A link in the {$language} text leads to no page of ours: ".Str::limit($error->getMessage(), 160);
        }

        return $problems;
    }

    /**
     * How the audit log names it.
     *
     * @return array{notice: string, title: string}
     */
    private static function name(CustomerNotice $notice): array
    {
        return ['notice' => $notice->uuid, 'title' => Str::limit($notice->title(), 100)];
    }

    /**
     * @template TCase of CustomerNoticeKind|CustomerNoticeAudience
     *
     * @param  array<int, TCase>  $cases
     * @param  callable(TCase): bool  $which
     * @return list<string>
     */
    private static function values(array $cases, callable $which): array
    {
        return array_values(array_map(fn (CustomerNoticeKind|CustomerNoticeAudience $case): string => $case->value, array_filter($cases, $which)));
    }
}
