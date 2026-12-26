<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Dns\DnsZones;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\MailForwarding\EmailForwards;
use App\MailForwarding\ForwardLog;
use App\MailForwarding\ForwardTexts;
use App\MailForwarding\MailAddresses;
use App\MailForwarding\MailRecords;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Settings\Groups\ForwardingSettings;
use App\Support\Localization\LocaleFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Email forwarding of one domain (P62): its addresses and where they go, the records that bring its email here, and what
 * became of the last messages. The rules live in App\MailForwarding. Without a service box there is no such page.
 */
class AccountEmailController
{
    use UsesCurrentAccount;

    public function show(Request $request, Domain $domain, MailRecords $records, ForwardingSettings $settings): View
    {
        $this->offered();
        $account = $this->own($request, $domain);
        $zone = $this->hostedZone($domain);
        $name = $request->query('address');
        $problem = null;

        try {
            $plan = $zone === null ? $records->elsewhere($domain) : $records->plan($zone);
        } catch (ClientAreaProblem $exception) {
            $plan = null;
            $problem = $exception->getMessage();
        }

        return view('account.email', [
            'domain' => $domain,
            'zone' => $zone,
            'onOurDns' => $zone !== null && DnsZones::usesNorthnameDns($domain),
            'plan' => $plan,
            'planProblem' => $problem,
            'aliases' => $domain->mailAliases()->with('routes.destination')->get(),
            'editing' => is_string($name) ? $domain->mailAliases()->where('local_part', $name)->with('destinations')->first() : null,
            'blocked' => match (true) {
                $this->customer($request)->roleIn($account)?->managesDomains() !== true => __('Only the account’s owners and technical members can do this.'),
                $domain->status !== DomainStatus::Active => __(':domain can’t be changed while it is not active.', ['domain' => LocaleFormat::domain($domain->name)]),
                $domain->isSuspended() => DomainActions::suspendedMessage($domain),
                default => null,
            },
            'most' => $settings->addressesPerDomain(),
            'limit' => $settings->messagesPerDomain(),
            'today' => ForwardLog::today($domain),
            'counts' => ForwardLog::counts($domain),
            'latest' => ForwardLog::latest($domain),
        ]);
    }

    public function store(Request $request, Domain $domain, EmailForwards $forwards): RedirectResponse
    {
        $this->offered();
        $this->own($request, $domain);

        $data = $request->validateWithBag('mailAlias', [
            'name' => ['required', 'string', 'max:320'],
            'mailboxes' => ['required', 'string', 'max:2000'],
        ], [], ['name' => __('Address'), 'mailboxes' => __('Forward to')]);
        $name = (string) $data['name'];
        $mailboxes = (string) $data['mailboxes'];

        // Each mistake next to the field it was made in.
        foreach (['name' => fn () => MailAddresses::localPart($domain, $name), 'mailboxes' => fn () => MailAddresses::mailboxes($domain, $mailboxes)] as $field => $check) {
            $this->orShow($check, $field, 'mailAlias');
        }

        $this->orShow(fn () => $forwards->set($domain, $this->customer($request), $name, $mailboxes), 'mailboxes', 'mailAlias');
        $waiting = MailDestination::query()
            ->whereNull('confirmed_at')
            ->whereHas('routes.alias', fn (Builder $alias) => $alias->where('domain_id', $domain->id)->where('local_part', MailAddresses::localPart($domain, $name)))
            ->pluck('asked_at');

        return $this->back($domain, match (true) {
            $waiting->isEmpty() => __('Saved. It works within a minute.'),
            $waiting->filter()->isEmpty() => __('Saved.'),
            default => __('Saved. We have written to the mailbox: email goes there once whoever reads it has said yes.'),
        });
    }

    public function destroy(Request $request, Domain $domain, MailAlias $alias, EmailForwards $forwards): RedirectResponse
    {
        $this->ofDomain($request, $domain, $alias);
        $address = ForwardTexts::address($alias);
        $this->orShow(fn () => $forwards->remove($alias, $this->customer($request)), 'alias', 'mailAliases');

        return $this->back($domain, __(':address is removed.', ['address' => $address]));
    }

    public function switch(Request $request, Domain $domain, MailAlias $alias, EmailForwards $forwards): RedirectResponse
    {
        $this->ofDomain($request, $domain, $alias);
        $on = $request->boolean('on');
        $this->orShow(fn () => $forwards->switch($alias, $this->customer($request), $on), 'alias', 'mailAliases');

        return $this->back($domain, $on
            ? __(':address is on again.', ['address' => ForwardTexts::address($alias)])
            : __(':address is switched off. Whoever writes to it hears that it takes no email.', ['address' => ForwardTexts::address($alias)]));
    }

    public function resume(Request $request, Domain $domain, MailAlias $alias, EmailForwards $forwards): RedirectResponse
    {
        $this->ofDomain($request, $domain, $alias);
        $this->orShow(fn () => $forwards->resume($alias, $this->customer($request)), 'alias', 'mailAliases');

        return $this->back($domain, __('We are trying again: email to :address goes on within a minute.', ['address' => ForwardTexts::address($alias)]));
    }

    /**
     * Sends a mailbox its link again.
     */
    public function ask(Request $request, Domain $domain, MailAlias $alias, MailDestination $destination, EmailForwards $forwards): RedirectResponse
    {
        $this->ofDomain($request, $domain, $alias);
        abort_unless($alias->destinations()->whereKey($destination->id)->exists(), 404);
        $this->orShow(fn () => $forwards->askAgain($alias, $destination, $this->customer($request)), 'alias', 'mailAliases');

        return $this->back($domain, __('We have sent the link to :address again.', ['address' => $destination->address]));
    }

    /**
     * Puts the records in that bring the domain's email here.
     */
    public function records(Request $request, Domain $domain, MailRecords $records): RedirectResponse
    {
        $this->offered();
        $this->own($request, $domain);
        $zone = $this->hostedZone($domain);
        abort_unless($zone instanceof DnsZone, 404);
        $shown = $request->input('fingerprint');
        $this->orShow(fn () => $records->apply($zone, $this->customer($request), is_string($shown) ? $shown : ''), 'records', 'mailRecords');

        return $this->back($domain, __('The domain’s email comes to us within a minute or two. You can undo it on the DNS page.'));
    }

    private function offered(): void
    {
        abort_unless(EmailForwards::offered(), 404);
    }

    /**
     * Another domain's address is not found at all, like another account's domain.
     */
    private function ofDomain(Request $request, Domain $domain, MailAlias $alias): void
    {
        $this->offered();
        $this->own($request, $domain);
        abort_unless($alias->getAttribute('domain_id') === $domain->id, 404);
    }

    private function orShow(callable $do, string $field, string $bag): void
    {
        try {
            $do();
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages([$field => $problem->getMessage()])->errorBag($bag);
        }
    }

    private function back(Domain $domain, string $status): RedirectResponse
    {
        return redirect()->route('account.domains.email', $domain)->with('status', $status);
    }

    private function hostedZone(Domain $domain): ?DnsZone
    {
        $zone = $domain->dnsZone()->where('status', DnsZoneStatus::Active->value)->first();

        return $zone instanceof DnsZone ? $zone : null;
    }
}
