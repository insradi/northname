<?php

namespace App\Renewals;

use App\Api\Webhooks\WebhookEvents;
use App\Checkout\PaymentMethods;
use App\ClientArea\DomainRenewals;
use App\ClientArea\DomainRestores;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\DomainNotice;
use App\Models\User;
use App\Notifications\DomainExpiryNotice;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification as StaffNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The emails about a domain's expiry (P42), each sent once per kind and expiry date (`domain_notices`):
 *
 * - reminders `northname.renewals.reminder_days` before expiry (60, 30, 7 and 1 days); a domain that reaches a
 *   reminder late, for example after a transfer, gets only the latest one;
 * - after expiry: expired, in redemption, the last week before it is lost, and deleted.
 *
 * They go to the account's owners and billing members, who can pay, and to the domain's holder when no member has the
 * holder's email address: the law has registrars tell the holder that a domain is expiring (Act 917/2014 § 170).
 * Nothing is sent while a paid renewal or restore is on its way to the registry.
 */
class RenewalNotices
{
    public function __construct(
        private readonly DomainRenewals $renewals,
        private readonly DomainRestores $restores,
        private readonly PaymentMethods $methods,
        private readonly WebhookEvents $webhooks,
    ) {}

    /**
     * Sends every notice that is due now.
     */
    public function run(): int
    {
        $sent = 0;
        $horizon = now()->addDays(max($this->reminderDays()));

        Domain::query()
            ->whereIn('status', [DomainStatus::Active->value, DomainStatus::Expired->value, DomainStatus::Redemption->value, DomainStatus::Deleted->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $horizon)
            // A domain deleted long ago has had its notices; this keeps the query to the domains that matter.
            ->where('expires_at', '>=', now()->subYear())
            ->chunkById(200, function (Collection $domains) use (&$sent): void {
                foreach ($domains as $domain) {
                    if ($this->remind($domain)) {
                        $sent++;
                    }
                }
            });

        return $sent;
    }

    /**
     * The notice due for this domain now, if any, sent. False when there is none, or it has gone already.
     */
    public function remind(Domain $domain, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $dates = ExpiryDates::for($domain);
        $kind = $dates === null ? null : $this->due($domain, $dates, $now);

        if ($dates === null || $kind === null || $this->sent($domain, $kind, $dates) || $this->renewals->underway($domain)) {
            return false;
        }

        $sent = $this->send($domain, $kind, $dates);

        // The account's own programs hear of it on the same day (P74).
        if ($sent) {
            $this->webhooks->expiring($domain, $kind, $dates);
        }

        return $sent;
    }

    /**
     * Which notice the calendar calls for now, before checking whether it has gone already.
     */
    public function due(Domain $domain, ExpiryDates $dates, CarbonInterface $now): ?string
    {
        $keptUntil = $dates->keptUntil();
        $lastWeek = config()->integer('northname.renewals.last_chance_days');

        return match ($domain->status) {
            DomainStatus::Active => $this->reminderDue($dates->daysLeft($now)),
            DomainStatus::Expired, DomainStatus::Redemption => $keptUntil !== null && $now->greaterThanOrEqualTo($keptUntil->subDays($lastWeek))
                ? NoticeKind::LAST_CHANCE
                : ($domain->status === DomainStatus::Expired ? NoticeKind::EXPIRED : NoticeKind::REDEMPTION),
            // Only just after it happened: a domain deleted long ago isn't news.
            DomainStatus::Deleted => $keptUntil !== null && $now->lessThan($keptUntil->addDays($lastWeek)) ? NoticeKind::DELETED : null,
            default => null,
        };
    }

    /**
     * Records the notice and sends it, unless it has gone already for this expiry date.
     *
     * @param  array<string, mixed>  $extra  Facts only this notice has (the order of an automatic renewal)
     * @param  bool  $toHolder  Also the holder's own email, when no member of the account has it
     */
    public function send(Domain $domain, string $kind, ExpiryDates $dates, array $extra = [], bool $toHolder = true): bool
    {
        // The read keeps hourly runs cheap; the claim is what makes two runs at once send it only once.
        if ($this->sent($domain, $kind, $dates) || ! $this->record($domain, $kind, $dates)) {
            return false;
        }

        $this->deliver($domain, $kind, $dates, $extra, $toHolder);

        return true;
    }

    /**
     * Sends a notice that has been claimed with record() already.
     *
     * @param  array<string, mixed>  $extra
     */
    public function deliver(Domain $domain, string $kind, ExpiryDates $dates, array $extra = [], bool $toHolder = true): void
    {
        $account = $domain->account()->firstOrFail();
        $payers = $account->payers();
        $holder = $toHolder ? $this->holderEmail($domain, $payers) : null;
        $notice = new DomainExpiryNotice($kind, $this->facts($domain, $dates) + $extra);

        DomainNotice::query()
            ->where('domain_id', $domain->id)
            ->where('kind', $kind)
            ->whereDate('expires_on', $dates->expiresAt->toDateString())
            ->update(['recipients' => $payers->count() + ($holder === null ? 0 : 1)]);

        // After the commit: a queued email must find the order it links to.
        DB::afterCommit(function () use ($payers, $holder, $notice, $kind, $domain, $account): void {
            if ($payers->isNotEmpty()) {
                Notification::send($payers, $notice);
            }

            if ($holder !== null) {
                Notification::route('mail', $holder)->notify((clone $notice)->locale($account->firstOwner()?->preferredLocale() ?? config()->string('app.locale')));
            }

            Audit::record('domain.expiry_notice_sent', null, [
                'domain' => $domain->name,
                'kind' => $kind,
                'recipients' => $payers->count() + ($holder === null ? 0 : 1),
            ], $account->id);
        });
    }

    /**
     * Claims the notice for this expiry date. False when it has been claimed before.
     */
    public function record(Domain $domain, string $kind, ExpiryDates $dates): bool
    {
        try {
            DomainNotice::create([
                'domain_id' => $domain->id,
                'kind' => $kind,
                'expires_on' => $dates->expiresAt->toDateString(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function sent(Domain $domain, string $kind, ExpiryDates $dates): bool
    {
        return $domain->notices()
            ->where('kind', $kind)
            ->whereDate('expires_on', $dates->expiresAt->toDateString())
            ->exists();
    }

    /**
     * A notice for staff in the admin panel, once per domain, kind and expiry date. Admin-facing: English only.
     */
    public function tellStaff(Domain $domain, string $kind, ExpiryDates $dates, string $title, string $body): void
    {
        if ($this->sent($domain, $kind, $dates) || ! $this->record($domain, $kind, $dates)) {
            return;
        }

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            StaffNotification::make()->warning()->title($title)->body($body)->sendToDatabase($staff);
        }
    }

    /**
     * What the email says, worked out now: dates, today's prices, the account's credit and how it can pay.
     *
     * @return array<string, mixed>
     */
    public function facts(Domain $domain, ExpiryDates $dates): array
    {
        $renew = $this->renewals->options($domain)[1] ?? null;
        $restore = $this->restores->quote($domain);
        $account = $domain->account()->firstOrFail();
        $credit = $account->creditBalanceCents();

        return [
            'domain' => $domain->name,
            'stage' => $domain->status->value,
            'expires_at' => $dates->expiresAt->toIso8601String(),
            'auto_renew' => (bool) $domain->auto_renew,
            'auto_renew_from' => $dates->autoRenewFrom()->toIso8601String(),
            // An automatic renewal already went for this expiry date and isn't on its way any more: it failed.
            'auto_renew_tried' => $this->sent($domain, NoticeKind::AUTO_RENEWED, $dates),
            'renew_by' => $dates->renewBy()?->toIso8601String(),
            'restore_by' => $dates->restoreBy()?->toIso8601String(),
            'kept_until' => $dates->keptUntil()?->toIso8601String(),
            'renew_cents' => $renew?->priceCents,
            'restore_cents' => $restore?->priceCents,
            'credit_cents' => $credit,
            'waiting_order' => $this->renewals->waitingOrder($domain)?->uuid,
            'methods' => array_keys($this->methods->available($account, $renew === null ? 0 : $renew->priceCents)),
        ];
    }

    /**
     * The latest reminder whose day has come: 20 days before expiry that is the 30-day one.
     */
    private function reminderDue(int $daysLeft): ?string
    {
        if ($daysLeft < 0) {
            return null;
        }

        $due = null;

        foreach ($this->reminderDays() as $days) {
            if ($daysLeft <= $days) {
                $due = NoticeKind::before($days);
            }
        }

        return $due;
    }

    /**
     * @return list<int> Largest first
     */
    private function reminderDays(): array
    {
        $days = array_values(array_filter(array_map(intval(...), (array) config('northname.renewals.reminder_days')), fn (int $day): bool => $day > 0));
        rsort($days);

        return $days === [] ? [30] : $days;
    }

    /**
     * The holder's email, when it isn't one the account's paying members already get the notice at.
     *
     * @param  Collection<int, User>  $payers
     */
    private function holderEmail(Domain $domain, Collection $payers): ?string
    {
        $holder = $domain->contacts()->wherePivot('role', DomainContactRole::Registrant->value)->first();

        if (! $holder instanceof Contact || $holder->email === '') {
            return null;
        }

        $email = mb_strtolower(trim($holder->email));

        foreach ($payers as $payer) {
            if (mb_strtolower(trim((string) $payer->email)) === $email) {
                return null;
            }
        }

        return $holder->email;
    }
}
