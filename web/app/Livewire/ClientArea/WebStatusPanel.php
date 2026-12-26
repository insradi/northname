<?php

namespace App\Livewire\ClientArea;

use App\Forwarding\LiveCheck;
use App\Forwarding\WebHosts;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * What a domain's visitors get on each of its forwarded and parked names (P61), tried for real: once the page has
 * loaded, again every few seconds while something is on its way, and when the customer asks.
 */
class WebStatusPanel extends Component
{
    /** After ten minutes of asking by itself the page leaves it to the customer. */
    private const TRIES = 75;

    #[Locked]
    public int $domainId;

    #[Locked]
    public int $tries = 0;

    /** @var array<string, array{status: array{0: string, 1: string}, text: string, settled: bool}>|null Null until the first try */
    #[Locked]
    public ?array $results = null;

    public function mount(Domain $domain): void
    {
        $this->domainId = $domain->id;
        $this->domain();
    }

    public function check(LiveCheck $check): void
    {
        $domain = $this->domain();

        // The page asks by itself too; more often than this helps nobody.
        if (! RateLimiter::attempt('web-check:'.$domain->id, 15, fn (): bool => true)) {
            return;
        }

        $this->results = $check->run($domain);
        $this->tries++;
    }

    public function render(WebHosts $hosts): View
    {
        $domain = $this->domain();
        $shown = $hosts->of($domain);

        return view('livewire.client-area.web-status-panel', [
            'domain' => $domain,
            'hosts' => $shown,
            'waiting' => $shown !== [] && $this->results !== null && $this->tries < self::TRIES && array_any($this->results, fn (array $result): bool => ! $result['settled']),
            'canManage' => $this->customer()->roleIn($domain->account()->firstOrFail())?->managesDomains() === true,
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
