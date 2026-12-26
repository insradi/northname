<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHistory;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\DnsZone;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A zone's change history in the client area (P64): everyone in the account sees who changed what and when; owners
 * and technical members can undo a change, which is a change of its own.
 */
class AccountDnsHistoryController
{
    use UsesCurrentAccount;

    public function index(Request $request, Domain $domain): View
    {
        $account = $this->own($request, $domain);
        $zone = $this->zone($domain);
        $since = now()->subMonths(config()->integer('northname.dns.history_months'));

        return view('account.dns-history', [
            'domain' => $domain,
            'zone' => $zone,
            'changes' => $zone->changes()->where('created_at', '>=', $since)->with(['user', 'undoneBy.user', 'undoes'])->paginate(25),
            'canUndo' => $this->customer($request)->roleIn($account)?->managesDomains() === true
                && $domain->status === DomainStatus::Active
                && $zone->status === DnsZoneStatus::Active,
        ]);
    }

    public function undo(Request $request, Domain $domain, DnsZoneChange $change, DnsHistory $history): RedirectResponse
    {
        $this->own($request, $domain);
        $zone = $this->zone($domain);

        // Another zone's change is not found at all, like another account's domain.
        abort_unless($change->getAttribute('dns_zone_id') === $zone->id, 404);

        try {
            $history->undo($change, $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['undo' => $problem->getMessage()])->errorBag('dnsHistory');
        }

        return redirect()->route('account.domains.dns.history', $domain)
            ->with('status', __('Undone. The nameservers publish the zone as it was within a minute or two.'));
    }

    private function zone(Domain $domain): DnsZone
    {
        $zone = $domain->dnsZone()->first();

        abort_unless($zone instanceof DnsZone, 404);

        return $zone;
    }
}
