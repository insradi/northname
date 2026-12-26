<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Dns\DnsZones;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Forwarding\BoxRecords;
use App\Forwarding\ForwardTarget;
use App\Forwarding\WebForwards;
use App\Forwarding\WebHost;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Domain;
use App\Models\WebForward;
use App\ServiceBox\BoxConfiguration;
use App\Support\Localization\LocaleFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Web forwarding and the parked page of one domain (P61). The rules live in App\Forwarding\WebForwards; what visitors
 * really get is tried by the panel on the page. Without a service box there is no such page.
 */
class AccountWebController
{
    use UsesCurrentAccount;

    public function show(Request $request, Domain $domain): View
    {
        $this->offered();
        $account = $this->own($request, $domain);
        $zone = $domain->dnsZone()->where('status', DnsZoneStatus::Active->value)->first();
        $name = $request->query('name');

        return view('account.web', [
            'domain' => $domain,
            // Our own DNS leads forwarded names to the box by itself; elsewhere the customer adds the records.
            'onOurDns' => $zone !== null && DnsZones::usesNorthnameDns($domain),
            'leads' => $zone === null ? [] : BoxRecords::names($zone),
            'addresses' => BoxRecords::addresses(),
            'boxHost' => BoxConfiguration::ownHosts()['forwarding'],
            'editing' => is_string($name) ? $domain->webForwards()->where('name', $name)->first() : null,
            'blocked' => match (true) {
                $this->customer($request)->roleIn($account)?->managesDomains() !== true => __('Only the account’s owners and technical members can do this.'),
                $domain->status !== DomainStatus::Active => __(':domain can’t be changed while it is not active.', ['domain' => LocaleFormat::domain($domain->name)]),
                $domain->isSuspended() => DomainActions::suspendedMessage($domain),
                default => null,
            },
        ]);
    }

    public function store(Request $request, Domain $domain, WebForwards $forwards): RedirectResponse
    {
        $this->offered();
        $this->own($request, $domain);

        $data = $request->validateWithBag('webForward', [
            'name' => ['nullable', 'string', 'max:253'],
            'www' => ['nullable', 'boolean'],
            'target' => ['required', 'string', 'max:2000'],
            'permanent' => ['required', 'boolean'],
            'keep_path' => ['nullable', 'boolean'],
        ], [], [
            'name' => __('Name'),
            'target' => __('Send visitors to'),
            'permanent' => __('Kind'),
        ]);

        $name = is_string($data['name'] ?? null) ? $data['name'] : '';
        $target = (string) $data['target'];

        // Each mistake next to the field it was made in.
        foreach (['name' => fn () => WebForwards::name($domain, $name), 'target' => fn () => ForwardTarget::parse($target)] as $field => $check) {
            try {
                $check();
            } catch (ClientAreaProblem $problem) {
                throw ValidationException::withMessages([$field => $problem->getMessage()])->errorBag('webForward');
            }
        }

        try {
            $set = $forwards->set($domain, $this->customer($request), $name, $target, (bool) $data['permanent'], (bool) ($data['keep_path'] ?? false), (bool) ($data['www'] ?? false));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['target' => $problem->getMessage()])->errorBag('webForward');
        }

        return redirect()->route('account.domains.web', $domain)->with('status', __('Visitors of :names are sent to :target. That works within a few minutes, and this page tries it out.', [
            'names' => implode(', ', array_map(fn (WebForward $forward): string => LocaleFormat::domain($forward->host), $set)),
            'target' => ForwardTarget::readable($set[0]->target ?? $target),
        ]));
    }

    public function destroy(Request $request, Domain $domain, WebForward $forward, WebForwards $forwards): RedirectResponse
    {
        $this->offered();
        $this->own($request, $domain);

        // Another domain's forward is not found at all, like another account's domain.
        abort_unless($forward->getAttribute('domain_id') === $domain->id, 404);

        try {
            $forwards->remove($forward, $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['forward' => $problem->getMessage()])->errorBag('webForwardOff');
        }

        return redirect()->route('account.domains.web', $domain)->with('status', __('Web forwarding of :name is switched off.', ['name' => LocaleFormat::domain($forward->host)]));
    }

    /**
     * What visitors see while the domain has no website.
     */
    public function page(Request $request, Domain $domain, WebForwards $forwards): RedirectResponse
    {
        $this->offered();
        $this->own($request, $domain);
        $page = $request->validateWithBag('webPage', ['page' => ['required', Rule::in(['none', WebHost::PARKED, WebHost::SALE])]])['page'];

        try {
            $forwards->setPage($domain, $this->customer($request), $page !== 'none', $page === WebHost::SALE);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['page' => $problem->getMessage()])->errorBag('webPage');
        }

        return redirect()->route('account.domains.web', $domain)->with('status', __('Saved. Visitors see the change within a few minutes.'));
    }

    /**
     * The page itself, as the service box shows it, in the reader's language.
     */
    public function preview(Request $request, Domain $domain, string $page): View
    {
        $this->offered();
        $this->own($request, $domain);

        // The page as the service box shows it, with its styles in it.
        SecurityHeaders::allow('style-src', SecurityHeaders::STYLES_IN_THE_PAGE);

        return view('service-box.page', [
            'kind' => $page,
            'locale' => app()->getLocale(),
            'name' => LocaleFormat::domain($domain->name),
            'contact' => '#',
        ]);
    }

    private function offered(): void
    {
        abort_unless(WebForwards::offered(), 404);
    }
}
