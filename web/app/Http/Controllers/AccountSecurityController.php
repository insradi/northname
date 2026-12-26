<?php

namespace App\Http\Controllers;

use App\Enums\AccountRole;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\DelayedChange;
use App\Security\ChangeDelay;
use App\Security\SecurityProblem;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The security page of the client area: the customer's own two-factor authentication (P40), and for the account the
 * change delay and the changes waiting for its owners (P49).
 */
class AccountSecurityController
{
    use UsesCurrentAccount;

    public function show(Request $request): View
    {
        $user = $this->customer($request);
        $account = $this->currentAccount($request);

        return view('account.security', [
            'user' => $user,
            'account' => $account,
            'isOwner' => $user->roleIn($account) === AccountRole::Owner,
            'waitingChanges' => $account->delayedChanges()
                ->where('status', DelayedChangeStatus::Waiting->value)
                ->oldest('effective_at')
                ->get(),
            'delayHours' => ChangeDelay::hours(),
        ]);
    }

    /**
     * Owners switch the delay. On is immediate; off is itself a change that waits for the owners.
     */
    public function changeDelay(Request $request, ChangeDelay $delay): RedirectResponse
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);
        $data = $request->validateWithBag('changeDelay', ['on' => ['required', 'boolean']]);
        $on = (bool) $data['on'];

        if ($user->roleIn($account) !== AccountRole::Owner) {
            throw ValidationException::withMessages(['on' => __('Only the account’s owners can switch the change delay.')])->errorBag('changeDelay');
        }

        if ($on === $account->delaysChanges()) {
            return redirect()->route('account.security');
        }

        if ($on) {
            $account->update(['change_delay' => true]);
            Audit::record('account.change_delay_on', $user, [], $account->id);

            return redirect()->route('account.security')->with('status', __('The change delay is on.'));
        }

        try {
            $held = $delay->hold($account, null, $user, DelayedChangeKind::ChangeDelayOff);
        } catch (SecurityProblem $problem) {
            throw ValidationException::withMessages(['on' => $problem->getMessage()])->errorBag('changeDelay');
        }

        return redirect()->route('account.security')->with('status', ChangeDelay::heldMessage($held));
    }

    /**
     * From the security page or a domain page: any owner, or whoever asked for the change.
     */
    public function cancelChange(Request $request, DelayedChange $delayedChange, ChangeDelay $delay): RedirectResponse
    {
        $account = $this->currentAccount($request);
        abort_unless($delayedChange->account_id === $account->id, 404);

        try {
            $delay->cancel($delayedChange, $this->customer($request));
        } catch (SecurityProblem $problem) {
            throw ValidationException::withMessages(['change' => $problem->getMessage()])->errorBag('delayedChanges');
        }

        return back()->with('status', __('The waiting change is cancelled.'));
    }
}
