<?php

namespace App\Livewire\ClientArea;

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsZones;
use App\Health\HealthChecks;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The health panel on a domain's page (P64): the latest check's findings in the reader's language, each with a link to
 * where it is fixed, and "Check now". While a check the customer asked for is running, the panel asks for news every
 * two seconds; the job does the work.
 */
class DomainHealthPanel extends Component
{
    #[Locked]
    public int $domainId;

    public string $problem = '';

    public function mount(Domain $domain): void
    {
        $this->domainId = $domain->id;
        $this->domain();
    }

    public function check(HealthChecks $checks): void
    {
        $this->problem = '';

        try {
            $checks->request($this->domain(), $this->customer());
        } catch (ClientAreaProblem $problem) {
            $this->problem = $problem->getMessage();
        }
    }

    public function render(): View
    {
        $domain = $this->domain();
        $check = $domain->healthCheck()->first();

        return view('livewire.client-area.domain-health-panel', [
            'domain' => $domain,
            'check' => $check,
            'report' => $check?->report(),
            'checking' => $check?->requested_at !== null,
            'onNorthnameDns' => $domain->dnsZone()->exists() && DnsZones::usesNorthnameDns($domain),
        ]);
    }

    private function customer(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && ! $user->is_staff, 403);

        return $user;
    }

    /**
     * The domain, for members of its account only: like the page it sits on, anyone else gets a 404.
     */
    private function domain(): Domain
    {
        $domain = Domain::query()->find($this->domainId);

        abort_unless($domain instanceof Domain && $this->customer()->accounts()->whereKey($domain->account_id)->exists(), 404);

        return $domain;
    }
}
