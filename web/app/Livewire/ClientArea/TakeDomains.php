<?php

namespace App\Livewire\ClientArea;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\CurrentAccount;
use App\Enums\AccountRole;
use App\Livewire\Concerns\ChoosesHolder;
use App\Models\Account;
use App\Models\DomainMove;
use App\Models\User;
use App\Portfolio\DomainMoves;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Accepting domains from another account (P66): into which of one's accounts, who holds them from then on, and the terms
 * that come with them.
 */
class TakeDomains extends Component
{
    use ChoosesHolder;

    public const KEEP = 'keep';

    public const REPLACE = 'replace';

    #[Locked]
    public string $move;

    public string $into = '';

    /** Empty until chosen: whether the holder changes is no detail. */
    public string $holder = '';

    /** @var array<string, bool> */
    public array $accepted = [];

    public ?string $problem = null;

    public function mount(DomainMove $domainMove): void
    {
        $this->move = $domainMove->uuid;
        $accounts = $this->accounts();
        $current = app(CurrentAccount::class)->for($this->user());
        $this->into = (string) (isset($accounts[(int) $current?->id]) ? $current?->id : array_key_first($accounts));
        $this->startWithHolder($this->holderAccount()?->contacts()->own()->orderByDesc('is_default')->orderBy('id')->first());
    }

    /**
     * Another account has other holders to choose from.
     */
    public function updatedInto(): void
    {
        $this->startWithHolder($this->holderAccount()?->contacts()->own()->orderByDesc('is_default')->orderBy('id')->first());
    }

    public function takeOver(DomainMoves $moves): mixed
    {
        $this->problem = null;
        $this->resetErrorBag();
        $move = $this->offer();
        $account = $this->holderAccount();
        $contact = null;

        if ($account === null) {
            $this->problem = __('Choose an account that you own.');

            return null;
        }

        if (! in_array($this->holder, [self::KEEP, self::REPLACE], true)) {
            $this->problem = __('Say who holds the domains from now on.');

            return null;
        }

        if ($this->holder === self::REPLACE) {
            $contact = $this->saveHolder(DomainMoves::backends($move));

            if ($contact === null) {
                $this->problem = __('Please check the holder’s details.');

                return null;
            }
        }

        try {
            $moves->accept($move, $this->user(), $account, $contact, array_keys(array_filter($this->accepted)));
        } catch (ClientAreaProblem $problem) {
            $this->problem = $problem->getMessage();

            return null;
        }

        app(CurrentAccount::class)->switchTo($this->user(), $account);
        session()->flash('status', __('The domains are yours now, in the account :account.', ['account' => $account->name]));

        return $this->redirectRoute('account.moves.show', $move);
    }

    public function render(DomainMoves $moves): View
    {
        $move = $this->offer();

        return view('livewire.client-area.take-domains', [
            'accounts' => $this->accounts(),
            'agreements' => $moves->agreements($move),
            ...$this->holderForm(DomainMoves::backends($move), app()->getLocale()),
        ]);
    }

    protected function holderAccount(): ?Account
    {
        return isset($this->accounts()[(int) $this->into]) ? Account::query()->find((int) $this->into) : null;
    }

    /**
     * The accounts that could take them: this person's own, other than the one they come from.
     *
     * @return array<int, string>
     */
    private function accounts(): array
    {
        $names = [];

        foreach ($this->user()->accounts()->wherePivot('role', AccountRole::Owner->value)->whereKeyNot($this->offer()->getAttribute('from_account_id'))->orderBy('name')->get() as $account) {
            $names[$account->id] = $account->name;
        }

        return $names;
    }

    private function offer(): DomainMove
    {
        $move = DomainMove::query()->where('uuid', $this->move)->firstOrFail();
        abort_unless(DomainMoves::isFor($move, $this->user()), 404);

        return $move;
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && ! $user->is_staff, 403);

        return $user;
    }
}
