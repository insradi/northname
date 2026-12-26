<?php

namespace App\Livewire\ClientArea;

use App\Checkout\NewOrders;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\CurrentAccount;
use App\Models\Account;
use App\Models\User;
use App\Portfolio\TransferList;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Pasting domains and their transfer codes (P66). What is fine goes into the cart, and only the lines with a problem stay in
 * the box. A Livewire page, because a plain form that comes back with mistakes would leave the codes in the session.
 */
class TransferIn extends Component
{
    private const PER_MINUTE = 10;

    public string $list = '';

    /** @var list<string> */
    #[Locked]
    public array $added = [];

    /** @var list<array{name: string, problem: string}> */
    #[Locked]
    public array $problems = [];

    public ?string $problem = null;

    public function takeOver(TransferList $transfers): void
    {
        $this->reset(['added', 'problems', 'problem']);
        $user = auth()->user();
        $account = $this->account();
        $key = 'transfer-in:'.$account->id;

        if (! NewOrders::open()) {
            $this->problem = NewOrders::closedText();

            return;
        }

        if (! $user instanceof User || $user->roleIn($account)?->managesMoney() !== true) {
            $this->problem = __('Only the account’s owners and billing members can do this.');

            return;
        }

        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            $this->problem = __('That was quick. Wait a minute, and go on.');

            return;
        }

        RateLimiter::hit($key);

        try {
            $result = $transfers->toCart($this->list, $account);
        } catch (ClientAreaProblem $problem) {
            $this->problem = $problem->getMessage();

            return;
        }

        $this->added = $result['added'];
        $this->problems = array_map(fn (array $row): array => ['name' => $row['name'], 'problem' => $row['problem']], $result['problems']);
        $this->list = implode("\n", array_column($result['problems'], 'line'));
        $this->dispatch('cart-updated');
    }

    public function render(): View
    {
        return view('livewire.client-area.transfer-in');
    }

    private function account(): Account
    {
        $user = auth()->user();
        $account = $user instanceof User ? app(CurrentAccount::class)->for($user) : null;
        abort_unless($account instanceof Account, 403);

        return $account;
    }
}
