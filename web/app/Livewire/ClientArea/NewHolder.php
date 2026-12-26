<?php

namespace App\Livewire\ClientArea;

use App\ClientArea\ClientAreaProblem;
use App\Livewire\Concerns\ChoosesHolder;
use App\Models\Account;
use App\Models\Domain;
use App\Models\User;
use App\Portfolio\HolderChanges;
use App\Security\SecurityProblem;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Asking for a new holder of a domain (P66), with the password, and the authenticator code where one is used.
 */
class NewHolder extends Component
{
    use ChoosesHolder;

    private const PER_MINUTE = 5;

    #[Locked]
    public int $domainId;

    public string $password = '';

    public string $code = '';

    public ?string $problem = null;

    public function mount(Domain $domain): void
    {
        $this->domainId = $domain->id;
        // Somebody else than the holder it has, so nobody is chosen in advance.
        $this->startWithHolder(null);
    }

    public function ask(HolderChanges $changes): mixed
    {
        $this->problem = null;
        $this->resetErrorBag();
        $domain = $this->domain();
        $user = $this->user();
        $key = 'holder-change:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            $this->problem = __('That was quick. Wait a minute, and go on.');

            return null;
        }

        RateLimiter::hit($key);

        // Before anything is saved: a member who may not do this doesn't leave a holder behind either.
        if ($user->roleIn($domain->account()->firstOrFail())?->managesTeam() !== true) {
            $this->problem = __('Only the account’s owners can do this.');

            return null;
        }

        $contact = $this->saveHolder([$domain->tld()->firstOrFail()->backend]);

        if ($contact === null) {
            $this->problem = __('Please check the holder’s details.');

            return null;
        }

        try {
            $changes->ask($domain, $user, $contact, $this->password, $this->code === '' ? null : $this->code);
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            $this->problem = $problem->getMessage();
            $this->reset(['password', 'code']);

            return null;
        }

        return $this->redirectRoute('account.domains.holder', $domain);
    }

    public function render(): View
    {
        return view('livewire.client-area.new-holder', [
            'twoFactor' => $this->user()->hasEnabledTwoFactorAuthentication(),
            ...$this->holderForm([$this->domain()->tld()->firstOrFail()->backend], app()->getLocale()),
        ]);
    }

    protected function holderAccount(): ?Account
    {
        return $this->domain()->account()->first();
    }

    private function domain(): Domain
    {
        $domain = Domain::query()->findOrFail($this->domainId);
        abort_unless($this->user()->accounts()->whereKey($domain->account_id)->exists(), 404);

        return $domain;
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && ! $user->is_staff, 403);

        return $user;
    }
}
