<?php

namespace App\Livewire\ClientArea;

use App\MailForwarding\MailLiveCheck;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Where a domain's email goes right now (P62), looked up once the page has loaded, again every few seconds while a change
 * is on its way, and when the customer asks.
 */
class MailStatusPanel extends Component
{
    /** After ten minutes of asking by itself the page leaves it to the customer. */
    private const TRIES = 75;

    #[Locked]
    public int $domainId;

    #[Locked]
    public int $tries = 0;

    /** @var array{status: array{0: string, 1: string}, text: string, here: bool, settled: bool}|null Null until the first look */
    #[Locked]
    public ?array $result = null;

    public function mount(Domain $domain): void
    {
        $this->domainId = $domain->id;
        $this->domain();
    }

    public function check(MailLiveCheck $check): void
    {
        $domain = $this->domain();

        // The page asks by itself too; more often than this helps nobody.
        if (! RateLimiter::attempt('mail-check:'.$domain->id, 15, fn (): bool => true)) {
            return;
        }

        $this->result = $check->run($domain);
        $this->tries++;
    }

    public function render(): View
    {
        return view('livewire.client-area.mail-status-panel', [
            'waiting' => $this->result !== null && ! $this->result['settled'] && $this->tries < self::TRIES,
        ]);
    }

    /**
     * The domain, for members of its account only: like the page it sits on, anyone else gets a 404.
     */
    private function domain(): Domain
    {
        $user = auth()->user();
        abort_unless($user instanceof User && ! $user->is_staff, 403);
        $domain = Domain::query()->find($this->domainId);
        abort_unless($domain instanceof Domain && $user->accounts()->whereKey($domain->account_id)->exists(), 404);

        return $domain;
    }
}
