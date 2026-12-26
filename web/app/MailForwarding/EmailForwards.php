<?php

namespace App\MailForwarding;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Dns\ZoneAccess;
use App\Enums\MailPauseReason;
use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\MailRoute;
use App\Models\User;
use App\Security\SecurityAlerts;
use App\ServiceBox\ServiceBox;
use App\Settings\Groups\ForwardingSettings;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * What customers do with email forwarding (P62): make an address of their domain that goes to mailboxes they have
 * elsewhere, change it, switch it off, remove it. The same people may do it as may edit the domain's records
 * (ZoneAccess). Where the domain's email goes at all is a matter of its MX record (MailRecords).
 *
 * Nothing here waits for the service box: it fetches its configuration by itself, within half a minute.
 */
class EmailForwards
{
    public function __construct(
        private readonly Destinations $destinations,
        private readonly ForwardingSettings $settings,
        private readonly SecurityAlerts $alerts,
    ) {}

    /**
     * Whether any of this can be offered: only a service box can do it.
     */
    public static function offered(): bool
    {
        return ServiceBox::inUse();
    }

    /**
     * Makes an address, or changes where one goes. New mailboxes get a link to confirm first.
     *
     * @throws ClientAreaProblem
     */
    public function set(Domain $domain, User $user, string $name, string $mailboxes): MailAlias
    {
        $this->guard($domain, $user);
        $localPart = MailAddresses::localPart($domain, $name);
        $addresses = MailAddresses::mailboxes($domain, $mailboxes);

        $alias = DB::transaction(function () use ($domain, $user, $localPart, $addresses): MailAlias {
            Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $account = $domain->account()->firstOrFail();
            $alias = MailAlias::query()->firstOrCreate(['domain_id' => $domain->id, 'local_part' => $localPart]);
            $most = $this->settings->addressesPerDomain();

            if ($alias->wasRecentlyCreated && $domain->mailAliases()->count() > $most) {
                throw new ClientAreaProblem(__('A domain can have at most :count forwarded addresses.', ['count' => $most]));
            }

            // The people of the account know their own mailboxes. Any other the address didn't go to before is told of (P51).
            $known = [...$alias->destinations()->pluck('address'), ...$account->users()->whereNotNull('email_verified_at')->pluck('email')];
            $new = array_values(array_diff($addresses, array_map(fn (mixed $address): string => mb_strtolower((string) $address), $known)));

            if ($new !== []) {
                $this->alerts->mailForwarded($domain, ForwardTexts::address($alias), $new, $user);
            }

            $ids = array_map(fn (string $address): int => $this->destinations->for($account, $address, $user)->id, $addresses);
            $alias->routes()->whereNotIn('mail_destination_id', $ids)->delete();

            foreach ($ids as $id) {
                MailRoute::query()->firstOrCreate(['mail_alias_id' => $alias->id, 'mail_destination_id' => $id]);
            }

            $this->unpause($alias);
            Audit::record('mail.alias_set', $user, ['domain' => $domain->name, 'address' => $alias->address(), 'to' => implode(', ', $addresses)], $domain->account_id);

            return $alias;
        });

        foreach ($alias->destinations()->whereNull('confirmed_at')->whereNull('stopped_at')->get() as $destination) {
            // One already asked today for another address knows.
            if ($destination->asked_at === null || $destination->asked_at->lt(now()->subDay())) {
                $this->destinations->ask($destination, $user, ForwardTexts::address($alias));
            }
        }

        return $alias;
    }

    /**
     * @throws ClientAreaProblem
     */
    public function remove(MailAlias $alias, User $user): void
    {
        $domain = $alias->domain()->firstOrFail();
        $this->guard($domain, $user);
        $address = $alias->address();
        $alias->delete();
        Audit::record('mail.alias_removed', $user, ['domain' => $domain->name, 'address' => $address], $domain->account_id);
    }

    /**
     * Off: whoever writes to the address hears that it takes no email. It keeps its mailboxes.
     *
     * @throws ClientAreaProblem
     */
    public function switch(MailAlias $alias, User $user, bool $on): void
    {
        $domain = $alias->domain()->firstOrFail();
        $this->guard($domain, $user);
        $alias->update(['enabled' => $on]);
        Audit::record('mail.alias_switched', $user, ['domain' => $domain->name, 'address' => $alias->address(), 'on' => $on], $domain->account_id);
    }

    /**
     * After a pause: the customer has looked into it, and its mailboxes are tried again.
     *
     * @throws ClientAreaProblem
     */
    public function resume(MailAlias $alias, User $user): void
    {
        $domain = $alias->domain()->firstOrFail();
        $this->guard($domain, $user);

        if ($alias->pause_reason === MailPauseReason::Staff) {
            throw new ClientAreaProblem(__('We have paused this address. Ask us why through support.'));
        }

        $this->unpause($alias);

        foreach ($alias->destinations()->whereNotNull('paused_at')->get() as $destination) {
            $this->destinations->resume($destination);

            // It never got its link.
            if ($destination->confirmed_at === null && $destination->stopped_at === null) {
                $this->destinations->ask($destination, $user, ForwardTexts::address($alias));
            }
        }

        Audit::record('mail.alias_resumed', $user, ['domain' => $domain->name, 'address' => $alias->address()], $domain->account_id);
    }

    /**
     * Sends a mailbox its confirmation link again.
     *
     * @throws ClientAreaProblem
     */
    public function askAgain(MailAlias $alias, MailDestination $destination, User $user): void
    {
        $this->guard($alias->domain()->firstOrFail(), $user);

        if ($destination->confirmed_at !== null || $destination->stopped_at !== null) {
            throw new ClientAreaProblem(__(':address has answered already.', ['address' => $destination->address]));
        }

        if (! $this->destinations->ask($destination, $user, ForwardTexts::address($alias))) {
            throw new ClientAreaProblem(__('We have sent the link to :address several times today. Look in its spam folder too, or try again tomorrow.', ['address' => $destination->address]));
        }
    }

    /**
     * Staff pause an address, after a report for instance, or let it go on.
     */
    public function pauseByStaff(MailAlias $alias, User $staff, bool $paused): void
    {
        $alias->update($paused
            ? ['paused_at' => now(), 'pause_reason' => MailPauseReason::Staff]
            : ['paused_at' => null, 'pause_reason' => null]);
        $domain = $alias->domain()->firstOrFail();
        Audit::record($paused ? 'mail.alias_paused' : 'mail.alias_resumed', $staff, ['domain' => $domain->name, 'address' => $alias->address()], $domain->account_id);
    }

    /**
     * What a customer changes by hand is looked at anew, except what staff paused.
     */
    private function unpause(MailAlias $alias): void
    {
        if ($alias->pause_reason !== MailPauseReason::Staff) {
            $alias->update(['paused_at' => null, 'pause_reason' => null]);
        }
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guard(Domain $domain, User $user): void
    {
        if (! self::offered()) {
            throw new ClientAreaProblem(__('Email forwarding isn’t available right now.'));
        }

        ZoneAccess::domain($domain, $user);

        if ($domain->isSuspended()) {
            throw new ClientAreaProblem(DomainActions::suspendedMessage($domain));
        }
    }
}
