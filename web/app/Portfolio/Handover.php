<?php

namespace App\Portfolio;

use App\ClientArea\DomainActions;
use App\Enums\DelayedChangeStatus;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationType;
use App\MailForwarding\Destinations;
use App\MailForwarding\ForwardTexts;
use App\Models\Account;
use App\Models\Contact;
use App\Models\DelayedChange;
use App\Models\DnsTemplateApplication;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\DomainNotice;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailRoute;
use App\Models\User;
use App\Privacy\Anonymiser;
use App\Privacy\HolderUse;
use App\Registry\Pipeline\OperationQueue;
use Illuminate\Support\Facades\DB;

/**
 * Domains go from one account to another with everything that keeps them working (P66): the zone and its records, web
 * forwarding, and forwarded email if the giver says so. What belongs to the giver stays or goes: a transfer code they have
 * seen stops working, the people of their account are no longer named in the DNS history, and what became of their email
 * is forgotten. DomainMoves decides whether it may happen; one of these is made for each move, inside its transaction.
 */
class Handover
{
    /** @var array<int, Contact> The giver's contact => its copy in the receiving account */
    private array $copies = [];

    /** @var list<int> */
    private array $moving = [];

    public function __construct(
        private readonly DomainActions $actions,
        private readonly OperationQueue $operations,
        private readonly Destinations $destinations,
        private readonly Anonymiser $anonymiser,
    ) {}

    /**
     * @param  list<Domain>  $domains
     */
    public function make(array $domains, Account $to, User $by, bool $withMail): void
    {
        $this->copies = [];
        $this->moving = array_map(fn (Domain $domain): int => $domain->id, $domains);

        foreach ($domains as $domain) {
            $this->move($domain, $to, $by, $withMail);
        }

        // A holder the giver knew only through these domains, which came from another account themselves.
        foreach (Contact::query()->whereIn('id', array_keys($this->copies))->where('came_with_domain', true)->get() as $contact) {
            if (! HolderUse::inUse($contact)) {
                $this->anonymiser->contact($contact);
            }
        }
    }

    private function move(Domain $domain, Account $to, User $by, bool $withMail): void
    {
        $codeIsOut = $this->actions->transferCode($domain)->isReady();
        $backend = $domain->tld()->firstOrFail()->backend;

        $this->contacts($domain, $to);
        $this->zone($domain, $to);
        $this->email($domain, $to, $by, $withMail);

        // Changes that waited for the giver's owners are nobody's any more.
        DelayedChange::query()->where('domain_id', $domain->id)->where('status', DelayedChangeStatus::Waiting->value)
            ->update(['status' => DelayedChangeStatus::Cancelled->value, 'cancelled_at' => now()]);
        // The new owners have had none of the reminders about the coming expiry.
        DomainNotice::query()->where('domain_id', $domain->id)->whereDate('expires_on', '>=', now()->toDateString())->delete();

        $domain->update(['account_id' => $to->id, 'for_sale' => false, 'auth_code' => null]);

        // With a code from before the move the giver could still take the domain away. A .fi domain is open only while it has
        // a key, and .ax's codes are fetched by hand; the others have a lock that may be off.
        $open = in_array($backend, [RegistryBackend::Dynadot, RegistryBackend::Ovh], true) && ! $domain->transfer_lock;

        if ($codeIsOut || $open) {
            $this->operations->queue($backend, RegistryOperationType::SetLock, ['locked' => true], $domain);
        }
    }

    /**
     * The holder stays, and the new account keeps their details from now on: a copy of its own, which it never offers for
     * other domains.
     */
    private function contacts(Domain $domain, Account $to): void
    {
        $roles = [];

        foreach (DomainContactRole::cases() as $role) {
            $contact = $domain->contacts()->withTrashed()->wherePivot('role', $role->value)->first();

            if ($contact !== null) {
                $roles[$role->value] = $this->copy($contact, $to);
            }
        }

        $domain->contacts()->detach();

        foreach ($roles as $role => $contact) {
            $domain->contacts()->attach($contact->id, ['role' => $role]);
        }
    }

    private function copy(Contact $contact, Account $to): Contact
    {
        if ($contact->account_id === $to->id) {
            return $contact;
        }

        if (isset($this->copies[$contact->id])) {
            return $this->copies[$contact->id];
        }

        $copy = $contact->replicate(['deleted_at']);
        $copy->forceFill(['account_id' => $to->id, 'is_default' => false, 'came_with_domain' => true])->save();

        // The registry's record of the holder goes along, unless other domains of the giver's have it too. Then the copy
        // gets one of its own the first time something in it changes.
        foreach ($contact->registryHandles()->get() as $handle) {
            $shared = Domain::query()
                ->whereNotIn('id', $this->moving)
                ->whereNotIn('status', array_map(fn (DomainStatus $status): string => $status->value, Domain::GONE))
                ->whereHas('tld', fn ($query) => $query->where('backend', $handle->getRawOriginal('backend')))
                ->whereHas('contacts', fn ($query) => $query->where('contacts.id', $contact->id))
                ->exists();

            if (! $shared) {
                $handle->update(['contact_id' => $copy->id]);
            }
        }

        return $this->copies[$contact->id] = $copy;
    }

    private function zone(Domain $domain, Account $to): void
    {
        $zone = $domain->dnsZone()->first();

        if ($zone === null) {
            return;
        }

        $zone->update(['account_id' => $to->id]);
        DnsZoneChange::query()->where('dns_zone_id', $zone->id)->update(['user_id' => null, 'before_move' => true]);
        DnsTemplateApplication::query()->where('dns_zone_id', $zone->id)->update(['user_id' => null]);
    }

    private function email(Domain $domain, Account $to, User $by, bool $along): void
    {
        MailForwardEvent::query()->where('domain_id', $domain->id)->delete();

        if (! $along) {
            $domain->mailAliases()->delete();

            return;
        }

        foreach ($domain->mailAliases()->with('routes.destination')->get() as $alias) {
            foreach ($alias->routes as $route) {
                $mailbox = $route->destination;

                if ($mailbox === null || (int) $mailbox->getAttribute('account_id') === $to->id) {
                    continue;
                }

                $theirs = $this->mailbox($mailbox, $to);

                if ($theirs->id === $mailbox->id) {
                    continue;
                }

                // Two of its mailboxes may be one and the same to the new account.
                if ($alias->routes()->where('mail_destination_id', $theirs->id)->exists()) {
                    $route->delete();

                    continue;
                }

                $route->update(['mail_destination_id' => $theirs->id]);

                if ($theirs->wasRecentlyCreated && $theirs->confirmed_at === null) {
                    DB::afterCommit(fn () => $this->destinations->ask($theirs, $by, ForwardTexts::address($alias)));
                }
            }
        }
    }

    /**
     * The mailbox in the new account. One that only the moved domains go to moves with them, and its reader's yes, and
     * the link they can say no with, stay good. One that the giver goes on using is asked again for the new account.
     */
    private function mailbox(MailDestination $mailbox, Account $to): MailDestination
    {
        $known = MailDestination::query()->where('account_id', $to->id)->where('address', $mailbox->address)->first();

        if ($known !== null) {
            return $known;
        }

        $usedElsewhere = MailRoute::query()
            ->where('mail_destination_id', $mailbox->id)
            ->whereHas('alias', fn ($query) => $query->whereNotIn('domain_id', $this->moving))
            ->exists();

        if (! $usedElsewhere) {
            $mailbox->update(['account_id' => $to->id]);

            return $mailbox;
        }

        $member = $to->users()->where('users.email', $mailbox->address)->whereNotNull('users.email_verified_at')->exists();

        return MailDestination::create([
            'account_id' => $to->id,
            'address' => $mailbox->address,
            'locale' => $mailbox->getAttribute('locale'),
            'confirmed_at' => $member ? now() : null,
        ]);
    }
}
