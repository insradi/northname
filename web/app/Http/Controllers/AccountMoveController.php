<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\Enums\AccountRole;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\Account;
use App\Models\DomainMove;
use App\Portfolio\DomainMoves;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Domains on their way between accounts (P66): the offers an account has made and those made to the person signed in, and
 * one of them with its answer. Accepting is App\Livewire\ClientArea\TakeDomains, because it may ask for a new holder.
 */
class AccountMoveController
{
    use UsesCurrentAccount;

    public function index(Request $request): View
    {
        $account = $this->currentAccount($request);
        $moves = DomainMove::query()->withCount('items')->latest('id');

        return view('account.moves', [
            'offers' => DomainMoves::offeredTo($this->customer($request))->with(['startedBy', 'fromAccount'])->withCount('items')->get(),
            'given' => (clone $moves)->where('from_account_id', $account->id)->limit(50)->get(),
            'taken' => (clone $moves)->where('to_account_id', $account->id)->with('fromAccount')->limit(50)->get(),
        ]);
    }

    public function show(Request $request, DomainMove $domainMove): View|Response
    {
        $user = $this->customer($request);
        $givers = $user->accounts()->whereKey($domainMove->getAttribute('from_account_id'))->first();
        $takers = $user->accounts()->whereKey($domainMove->getAttribute('to_account_id'))->first();
        $isMine = DomainMoves::isFor($domainMove, $user);

        // Whoever has the link and isn't the one it was sent to is most likely signed in with another address. Nothing else
        // about the offer is said.
        if ($givers === null && $takers === null && ! $isMine) {
            return response()->view('account.move-elsewhere', [], 403);
        }

        $role = $givers === null ? null : $user->roleIn($givers);

        return view('account.move', [
            'move' => $domainMove,
            'items' => $domainMove->items()->with('domain')->get(),
            'giver' => $givers !== null,
            'answers' => $isMine && $domainMove->status->isOpen(),
            'taker' => $takers,
            'canCancel' => $role === AccountRole::Owner || ($role !== null && (int) $domainMove->getAttribute('started_by') === $user->id),
            'changes' => $takers === null ? collect() : $domainMove->holderChanges()->with(['domain', 'contact'])->get()->keyBy('domain_id'),
            'waitingChanges' => $givers instanceof Account
                ? $givers->delayedChanges()->where('status', DelayedChangeStatus::Waiting->value)->where('kind', DelayedChangeKind::MoveDomains->value)->where('payload->move', $domainMove->uuid)->get()
                : collect(),
            'isOwner' => $role === AccountRole::Owner,
        ]);
    }

    public function cancel(Request $request, DomainMove $domainMove, DomainMoves $moves): RedirectResponse
    {
        $this->memberOf($request, (int) $domainMove->getAttribute('from_account_id'));

        return $this->answer(fn () => $moves->cancel($domainMove, $this->customer($request)), $domainMove, __('The offer is called off. The domains stay in this account.'));
    }

    public function decline(Request $request, DomainMove $domainMove, DomainMoves $moves): RedirectResponse
    {
        abort_unless(DomainMoves::isFor($domainMove, $this->customer($request)), 404);

        return $this->answer(fn () => $moves->decline($domainMove, $this->customer($request)), $domainMove, __('You have turned the offer down, and we have told them.'));
    }

    /**
     * @param  callable(): void  $do
     */
    private function answer(callable $do, DomainMove $move, string $status): RedirectResponse
    {
        try {
            $do();
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['move' => $problem->getMessage()])->errorBag('move');
        }

        return redirect()->route('account.moves.show', $move)->with('status', $status);
    }
}
