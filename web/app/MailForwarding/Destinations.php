<?php

namespace App\MailForwarding;

use App\ClientArea\ClientAreaProblem;
use App\Enums\MailPauseReason;
use App\Models\Account;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailRoute;
use App\Models\User;
use App\Notifications\ConfirmForwarding;
use App\Notifications\ForwardingPaused;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The mailboxes customers forward to (P62). Each says yes once, through a link only its reader gets, so that nobody can
 * have us fill a stranger's mailbox; with the same link its reader can say no at any time. A customer's own sign-in
 * address, which is confirmed already, counts as a yes. A mailbox that refuses our mail, or whose reader marks it as spam,
 * is paused: carrying on would harm the delivery of everybody's mail.
 */
class Destinations
{
    private const DAY = 86400;

    public function __construct(private readonly SecurityAlerts $people) {}

    /**
     * The account's mailbox by this address, made when it is new.
     *
     * @throws ClientAreaProblem When too many new ones still wait for an answer
     */
    public function for(Account $account, string $address, User $by): MailDestination
    {
        $destination = MailDestination::query()->where('account_id', $account->id)->where('address', $address)->first();

        if ($destination === null) {
            $waiting = MailDestination::query()->where('account_id', $account->id)->whereNull('confirmed_at')->whereNull('stopped_at')->count();

            if ($waiting >= config()->integer('northname.mail_forwarding.max_unconfirmed') && ! $this->isMembers($account, $address)) {
                throw new ClientAreaProblem(__('Several mailboxes haven’t answered our confirmation email yet. Wait for them, or remove the addresses that go there.'));
            }

            $destination = MailDestination::create(['account_id' => $account->id, 'address' => $address, 'locale' => $by->preferredLocale()]);
        }

        if ($destination->confirmed_at === null && $destination->stopped_at === null && $this->isMembers($account, $address)) {
            $destination->update(['confirmed_at' => now()]);
        }

        return $destination;
    }

    /**
     * Sends the link that says yes or no. Returns false when this mailbox has had enough of them for a day, whoever
     * asks: nobody floods a stranger through us.
     */
    public function ask(MailDestination $destination, ?User $by, string $alias): bool
    {
        $key = 'mail-confirm:'.hash('sha256', $destination->address);

        if (RateLimiter::tooManyAttempts($key, config()->integer('northname.mail_forwarding.confirmations_per_day'))) {
            return false;
        }

        RateLimiter::hit($key, self::DAY);
        Notification::route('mail', $destination->address)->notify((new ConfirmForwarding($alias, self::link($destination)))->locale((string) $destination->getAttribute('locale')));
        $destination->update(['asked_at' => now()]);
        Audit::record('mail.destination_asked', $by, ['to' => $destination->address], $destination->account_id);

        return true;
    }

    /**
     * The mailbox's own page. The link has no end: it is also how its reader stops the forwarding, years later.
     */
    public static function link(MailDestination $destination): string
    {
        return URL::signedRoute('forwarded-mail.show', ['destination' => $destination->getAttribute('uuid')]);
    }

    /**
     * The reader's answer.
     */
    public function answer(MailDestination $destination, bool $yes): void
    {
        $destination->update($yes
            ? ['confirmed_at' => $destination->confirmed_at ?? now(), 'stopped_at' => null, 'paused_at' => null, 'pause_reason' => null, 'pause_detail' => null]
            : ['stopped_at' => now()]);
        Audit::record($yes ? 'mail.destination_confirmed' : 'mail.destination_stopped', null, ['to' => $destination->address], $destination->account_id);
    }

    /**
     * Our question came back for good: there is no such mailbox, mostly because somebody mistyped it.
     */
    public function questionBounced(string $address, string $detail): void
    {
        foreach ($this->unanswered($address) as $destination) {
            $this->pause($destination, MailPauseReason::Bounces, $detail);
        }
    }

    /**
     * Its reader marked our question as spam. That is a no.
     */
    public function questionUnwanted(string $address): void
    {
        foreach ($this->unanswered($address) as $destination) {
            $this->answer($destination, false);
        }
    }

    /**
     * @return Collection<int, MailDestination>
     */
    private function unanswered(string $address): Collection
    {
        return MailDestination::query()->where('address', $address)->whereNull('confirmed_at')->whereNull('stopped_at')->get();
    }

    /**
     * Nothing goes there until somebody looks into it. The people who can hear why, once.
     */
    public function pause(MailDestination $destination, MailPauseReason $reason, string $detail): void
    {
        $detail = Str::limit(trim($detail), 480, '…');
        $paused = MailDestination::query()->whereKey($destination->id)->whereNull('paused_at')->update([
            'paused_at' => now(),
            'pause_reason' => $reason->value,
            'pause_detail' => $detail === '' ? null : $detail,
        ]);

        if ($paused === 0) {
            return;
        }

        $destination->refresh();
        Audit::record('mail.destination_paused', null, ['to' => $destination->address, 'reason' => $reason->value], $destination->account_id);
        $account = $destination->account()->firstOrFail();
        $domain = $destination->routes()->with('alias.domain')->get()->map(fn (MailRoute $route): ?string => $route->alias?->domain?->name)->filter()->first();

        if (is_string($domain)) {
            Notification::send($this->people->recipients($account), new ForwardingPaused($domain, $destination->address, $reason, $destination->pause_detail));
        }
    }

    public function resume(MailDestination $destination): void
    {
        $destination->update(['paused_at' => null, 'pause_reason' => null, 'pause_detail' => null]);
    }

    /**
     * The addresses that go to this mailbox, as its reader sees them.
     *
     * @return list<string>
     */
    public static function addressesTo(MailDestination $destination): array
    {
        $addresses = [];

        foreach ($destination->routes()->with('alias.domain')->get() as $route) {
            if ($route->alias instanceof MailAlias) {
                $addresses[] = ForwardTexts::address($route->alias);
            }
        }

        sort($addresses);

        return $addresses;
    }

    /**
     * Whether it is the confirmed sign-in address of somebody in the account.
     */
    private function isMembers(Account $account, string $address): bool
    {
        return $account->users()->where('users.email', $address)->whereNotNull('users.email_verified_at')->exists();
    }
}
