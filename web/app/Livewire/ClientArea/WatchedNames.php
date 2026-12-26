<?php

namespace App\Livewire\ClientArea;

use App\Enums\WatchStage;
use App\Models\Account;
use App\Models\NameWatch;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The names an account has us watch and how things stand (P65). While a new one is being looked up, the page asks again
 * every few seconds.
 */
class WatchedNames extends Component
{
    /** After five minutes of asking by itself the page leaves it to the customer. */
    private const TRIES = 100;

    #[Locked]
    public int $accountId;

    #[Locked]
    public int $tries = 0;

    public function mount(Account $account): void
    {
        $this->accountId = $account->id;
    }

    public function look(): void
    {
        $this->tries++;
    }

    public function render(): View
    {
        $account = $this->account();
        // What the customer can do something about comes first, what is over last.
        $watches = NameWatch::query()->where('account_id', $account->id)->with(['tld', 'user'])->get()
            ->sort(fn (NameWatch $a, NameWatch $b): int => [self::rank($a), $a->domain] <=> [self::rank($b), $b->domain])
            ->values();

        return view('livewire.client-area.watched-names', [
            'watches' => $watches,
            'waiting' => $this->tries < self::TRIES && $watches->contains(fn (NameWatch $watch): bool => $watch->ended_at === null && $watch->stage === WatchStage::New),
            'several' => $account->users()->count() > 1,
        ]);
    }

    private static function rank(NameWatch $watch): int
    {
        return match (true) {
            $watch->stage === WatchStage::Free => 0,
            $watch->ended_at !== null => 9,
            $watch->stage === WatchStage::Deleting => 1,
            $watch->stage === WatchStage::Redemption => 2,
            $watch->stage === WatchStage::Expired => 3,
            $watch->stage === WatchStage::New => 4,
            default => 5,
        };
    }

    /**
     * For members of the account only, like the page it sits on.
     */
    private function account(): Account
    {
        $user = auth()->user();
        abort_unless($user instanceof User && ! $user->is_staff, 403);
        $account = $user->accounts()->whereKey($this->accountId)->first();
        abort_unless($account instanceof Account, 404);

        return $account;
    }
}
