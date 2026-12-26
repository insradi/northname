<?php

namespace App\Abuse;

use App\Enums\DomainContactRole;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\User;
use App\Security\SecurityAlerts;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notifications;

/**
 * Tells the people behind a domain about abuse (P48): its account's owners and technical members, who can put the
 * website or the DNS right, and the holder's own email when none of them has it, since the holder answers for the
 * domain. Each in their own language; the holder in the first owner's.
 */
class HolderNotices
{
    public function __construct(private readonly SecurityAlerts $alerts) {}

    /**
     * Sends after the surrounding commit. Returns how many people it goes to.
     */
    public function send(Domain $domain, Notification $notice): int
    {
        $account = $domain->account()->first();

        if ($account === null) {
            return 0;
        }

        $members = $this->alerts->recipients($account);
        $holder = $this->holderEmail($domain, $members);
        $locale = $account->firstOwner()?->preferredLocale() ?? config()->string('app.locale');

        DB::afterCommit(function () use ($members, $holder, $notice, $locale): void {
            if ($members->isNotEmpty()) {
                Notifications::send($members, $notice);
            }

            if ($holder !== null) {
                Notifications::route('mail', $holder)->notify((clone $notice)->locale($locale));
            }
        });

        return $members->count() + ($holder === null ? 0 : 1);
    }

    /**
     * @param  Collection<int, User>  $members
     */
    private function holderEmail(Domain $domain, Collection $members): ?string
    {
        $holder = $domain->contacts()->wherePivot('role', DomainContactRole::Registrant->value)->first();

        if (! $holder instanceof Contact || $holder->email === '') {
            return null;
        }

        $email = mb_strtolower(trim($holder->email));

        foreach ($members as $member) {
            if (mb_strtolower(trim((string) $member->email)) === $email) {
                return null;
            }
        }

        return $email;
    }
}
