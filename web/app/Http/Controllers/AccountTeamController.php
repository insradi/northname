<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\TeamMembers;
use App\Enums\AccountRole;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\User;
use App\Security\ChangeDelay;
use App\Security\SecurityProblem;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who works in the account and in what role (P40). Owners add, change and remove members; anyone can leave.
 */
class AccountTeamController
{
    use UsesCurrentAccount;

    public function index(Request $request): View
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);

        return view('account.team', [
            'account' => $account,
            'members' => $account->users()->orderBy('name')->get(),
            'canManage' => $user->roleIn($account)?->managesTeam() === true,
            'roles' => AccountRole::cases(),
        ]);
    }

    public function store(Request $request, TeamMembers $team): RedirectResponse
    {
        $account = $this->currentAccount($request);

        $data = $request->validateWithBag('addMember', [
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', Rule::enum(AccountRole::class)],
        ], [], ['email' => __('Email'), 'role' => __('Role')]);

        try {
            $member = $team->add($account, $this->customer($request), (string) $data['email'], AccountRole::from((string) $data['role']));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['email' => $problem->getMessage()])->errorBag('addMember');
        }

        return redirect()->route('account.team')->with('status', __(':name is now in this account.', ['name' => $member->name]));
    }

    public function update(Request $request, User $member, TeamMembers $team): RedirectResponse
    {
        $account = $this->currentAccount($request);
        $data = $request->validateWithBag('team', ['role' => ['required', Rule::enum(AccountRole::class)]]);

        try {
            $held = $team->changeRole($account, $this->customer($request), $member, AccountRole::from((string) $data['role']));
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            throw ValidationException::withMessages(['member' => $problem->getMessage()])->errorBag('team');
        }

        return redirect()->route('account.team')->with('status', $held === null
            ? __('The role of :name is saved.', ['name' => $member->name])
            : ChangeDelay::heldMessage($held));
    }

    public function destroy(Request $request, User $member, TeamMembers $team): RedirectResponse
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);

        try {
            $held = $team->remove($account, $user, $member);
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            throw ValidationException::withMessages(['member' => $problem->getMessage()])->errorBag('team');
        }

        if ($held !== null) {
            return redirect()->route('account.team')->with('status', ChangeDelay::heldMessage($held));
        }

        // Someone who left works in another of their accounts from now on (CurrentAccount picks it).
        if ($member->is($user)) {
            return redirect()->route('account')->with('status', __('You left :account.', ['account' => $account->name]));
        }

        return redirect()->route('account.team')->with('status', __(':name is no longer in this account.', ['name' => $member->name]));
    }
}
