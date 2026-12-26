<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Dns\DnsHosting;
use App\Dns\DnsZones;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordInput;
use App\Enums\DelayedChangeKind;
use App\Enums\DnsRecordType;
use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\DelayedChange;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Security\ChangeDelay;
use App\Security\SecurityProblem;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Northname DNS for one domain (P41): the zone and its records, pointing the domain at it, DNSSEC, and deleting the
 * zone. The rules live in App\Dns (DnsHosting, RecordInput, RecordRules); nothing here talks to the provider or a
 * registry. Each form reports its problems in its own error bag.
 */
class AccountDnsController
{
    use UsesCurrentAccount;

    public function show(Request $request, Domain $domain, DomainActions $actions): View
    {
        $account = $this->own($request, $domain);
        $role = $this->customer($request)->roleIn($account);
        $zone = $domain->dnsZone()->first();

        return view('account.dns', [
            'account' => $account,
            'domain' => $domain,
            'tld' => $domain->tld()->firstOrFail(),
            'zone' => $zone,
            'records' => $zone === null ? collect() : $this->sorted($zone),
            'applications' => $zone === null ? collect() : $zone->templateApplications()->with('user')->limit(10)->get(),
            'onNorthnameDns' => DnsZones::usesNorthnameDns($domain),
            'nameservers' => DnsZones::nameservers(),
            'canManage' => $role?->managesDomains() === true,
            'changeable' => $domain->status === DomainStatus::Active,
            'nameserversPending' => $actions->pending($domain, [RegistryOperationType::SetNameservers])
                || $actions->waitingForOwners($domain, [DelayedChangeKind::Nameservers]),
            'dsPending' => $actions->pending($domain, [RegistryOperationType::AddDs, RegistryOperationType::RemoveDs]),
            'types' => DnsRecordType::cases(),
            'ttls' => RecordInput::ttls(),
        ]);
    }

    public function host(Request $request, Domain $domain, DnsHosting $hosting): RedirectResponse
    {
        $this->own($request, $domain);

        try {
            $hosting->host($domain, $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['zone' => $problem->getMessage()])->errorBag('dnsZone');
        }

        return redirect()->route('account.domains.dns', $domain)->with('status', DnsZones::usesNorthnameDns($domain)
            ? __('The zone is ready at :brand DNS, and the domain already points here.')
            : __('The zone is ready at :brand DNS. Add the records your website and email need, then point the domain here.'));
    }

    public function delegate(Request $request, Domain $domain, DnsHosting $hosting): RedirectResponse
    {
        $this->own($request, $domain);

        try {
            $result = $hosting->delegate($domain, $this->customer($request));
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            throw ValidationException::withMessages(['delegate' => $problem->getMessage()])->errorBag('dnsDelegate');
        }

        return redirect()->route('account.domains.dns', $domain)->with('status', $result instanceof DelayedChange
            ? ChangeDelay::heldMessage($result)
            : __('The nameserver change is on its way to the registry. The domain uses :brand DNS once the registry has made it.'));
    }

    public function store(Request $request, Domain $domain, DnsHosting $hosting): RedirectResponse
    {
        $this->own($request, $domain);
        $zone = $this->zone($domain);
        $draft = $this->draft($request, $zone, 'dnsRecord');

        try {
            $hosting->addRecord($zone, $this->customer($request), $draft);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['value' => $problem->getMessage()])->errorBag('dnsRecord');
        }

        return redirect()->route('account.domains.dns', $domain)
            ->with('status', __('Record added. The nameservers publish it within a minute or two.'));
    }

    public function edit(Request $request, Domain $domain, DnsRecord $record): View
    {
        $account = $this->own($request, $domain);
        $zone = $this->zone($domain);
        $this->inZone($record, $zone);

        abort_unless($this->customer($request)->roleIn($account)?->managesDomains() === true, 403);

        return view('account.dns-record', [
            'domain' => $domain,
            'zone' => $zone,
            'record' => $record,
            'types' => DnsRecordType::cases(),
            'ttls' => RecordInput::ttls(),
        ]);
    }

    public function update(Request $request, Domain $domain, DnsRecord $record, DnsHosting $hosting): RedirectResponse
    {
        $this->own($request, $domain);
        $zone = $this->zone($domain);
        $this->inZone($record, $zone);
        $draft = $this->draft($request, $zone, 'dnsRecordEdit');

        try {
            $hosting->updateRecord($record, $this->customer($request), $draft);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['value' => $problem->getMessage()])->errorBag('dnsRecordEdit');
        }

        return redirect()->route('account.domains.dns', $domain)
            ->with('status', __('Record changed. The nameservers publish it within a minute or two.'));
    }

    public function destroy(Request $request, Domain $domain, DnsRecord $record, DnsHosting $hosting): RedirectResponse
    {
        $this->own($request, $domain);
        $zone = $this->zone($domain);
        $this->inZone($record, $zone);

        try {
            $hosting->deleteRecord($record, $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['record' => $problem->getMessage()])->errorBag('dnsRecordDelete');
        }

        return redirect()->route('account.domains.dns', $domain)
            ->with('status', __('Record removed. The nameservers stop publishing it within a minute or two.'));
    }

    public function dnssec(Request $request, Domain $domain, DnsHosting $hosting): RedirectResponse
    {
        $this->own($request, $domain);
        $zone = $this->zone($domain);
        $on = (bool) $request->validateWithBag('dnssec', ['on' => ['required', 'boolean']])['on'];

        try {
            if ($on) {
                $hosting->turnOnDnssec($zone, $this->customer($request));
            } else {
                $hosting->turnOffDnssec($zone, $this->customer($request));
            }
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['on' => $problem->getMessage()])->errorBag('dnssec');
        }

        return redirect()->route('account.domains.dns', $domain)->with('status', $on
            ? __('DNSSEC is being switched on. The zone is signed first, and its DS record goes to the registry once our nameservers serve the key, usually within an hour or two.')
            : __('DNSSEC is being switched off. The DS record leaves the registry first, and the zone stays signed for two more days so no resolver is caught out.'));
    }

    public function destroyZone(Request $request, Domain $domain, DnsHosting $hosting): RedirectResponse
    {
        $this->own($request, $domain);

        try {
            $hosting->deleteZone($this->zone($domain), $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['zone' => $problem->getMessage()])->errorBag('dnsZoneDelete');
        }

        return redirect()->route('account.domains.dns', $domain)
            ->with('status', __('The zone is being deleted from :brand DNS.'));
    }

    /**
     * What the form sent, checked: the name first (its mistakes go next to the name), then the value.
     */
    private function draft(Request $request, DnsZone $zone, string $bag): RecordDraft
    {
        $data = $request->validateWithBag($bag, [
            'name' => ['nullable', 'string', 'max:253'],
            'type' => ['required', Rule::enum(DnsRecordType::class)],
            'value' => ['required', 'string', 'max:5000'],
            'ttl' => ['required', 'integer', Rule::in(RecordInput::ttls())],
        ], [], [
            'name' => __('Name'),
            'type' => __('Type'),
            'value' => __('Value'),
            'ttl' => __('TTL'),
        ]);

        $name = is_string($data['name'] ?? null) ? $data['name'] : '';

        try {
            RecordInput::owner($name, $zone->name);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['name' => $problem->getMessage()])->errorBag($bag);
        }

        try {
            return RecordInput::parse($zone->name, $name, DnsRecordType::from((string) $data['type']), (string) $data['value'], (int) $data['ttl']);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['value' => $problem->getMessage()])->errorBag($bag);
        }
    }

    private function zone(Domain $domain): DnsZone
    {
        $zone = $domain->dnsZone()->first();

        abort_unless($zone instanceof DnsZone, 404);

        return $zone;
    }

    private function inZone(DnsRecord $record, DnsZone $zone): void
    {
        // Another zone's record is not found at all, like another account's domain.
        abort_unless($record->dns_zone_id === $zone->id, 404);
    }

    /**
     * The zone's records for the page: the zone itself first, then by name, type and value.
     *
     * @return Collection<int, DnsRecord>
     */
    private function sorted(DnsZone $zone): Collection
    {
        return $zone->records()->get()
            ->sortBy(fn (DnsRecord $record): string => ($record->name === '@' ? '0 ' : '1 ').$record->name.' '.$record->type->value.' '.$record->content)
            ->values();
    }
}
