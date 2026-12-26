<?php

namespace App\ClientArea;

use App\Enums\AccountRole;
use App\Enums\DelayedChangeKind;
use App\Models\Account;
use App\Models\DelayedChange;
use App\Models\User;
use App\Notifications\AddedToAccount;
use App\Security\ChangeDelay;
use App\Security\SecurityAlerts;
use App\Security\SecurityProblem;
use App\Support\Audit;
use Illuminate\Support\Str;

/**
 * Who else works in an account, and in what role (P40): owners run everything, billing members handle renewals,
 * credit and invoices, technical members handle nameservers, DNSSEC and transfers. Only owners change the team, and an
 * account always keeps at least one owner. Anyone may leave an account they are in, except its last owner.
 *
 * Someone must already have a Northname account to be added, and they are told by email. So are the owners (P51), and the
 * page asks for the password first: whoever gets into an account this way can give its domains away with a password of their own.
 *
 * With the account's change delay on (P49), removing someone else or taking the owner role from someone waits for
 * the owners; these methods then return the held change.
 */
class TeamMembers
{
    public function __construct(
        private readonly ChangeDelay $delay,
        private readonly SecurityAlerts $alerts,
    ) {}

    /**
     * @throws ClientAreaProblem
     */
    public function add(Account $account, User $by, string $email, AccountRole $role): User
    {
        $this->guardOwner($account, $by);

        $member = User::query()->where('email', Str::lower(trim($email)))->first();

        if ($member === null || $member->is_staff || $member->isClosed() || ! $member->hasVerifiedEmail()) {
            throw new ClientAreaProblem(__('Nobody with that email address has a :brand account yet. Ask them to create one first, then add them here.'));
        }

        if ($member->roleIn($account) !== null) {
            throw new ClientAreaProblem(__(':name is already in this account.', ['name' => $member->name]));
        }

        $account->users()->attach($member->id, ['role' => $role->value]);
        $member->notify(new AddedToAccount($account, $by, $role));

        Audit::record('account.member_added', $by, ['member' => $member->id, 'role' => $role->value], $account->id);
        $this->alerts->memberAdded($account, $by, $member, $role);

        return $member;
    }

    /**
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function changeRole(Account $account, User $by, User $member, AccountRole $role): ?DelayedChange
    {
        $this->guardOwner($account, $by);
        $current = $member->roleIn($account);

        if ($current === null) {
            throw new ClientAreaProblem(__(':name is not in this account.', ['name' => $member->name]));
        }

        if ($current === $role) {
            return null;
        }

        if ($current === AccountRole::Owner && $this->owners($account) === 1) {
            throw new ClientAreaProblem(__('An account needs at least one owner. Make someone else an owner first.'));
        }

        if ($current === AccountRole::Owner && $this->delay->applies($account)) {
            return $this->delay->hold($account, null, $by, DelayedChangeKind::DemoteOwner, ['member' => $member->id, 'role' => $role->value]);
        }

        $account->users()->updateExistingPivot($member->id, ['role' => $role->value]);

        Audit::record('account.member_role_changed', $by, ['member' => $member->id, 'from' => $current->value, 'to' => $role->value], $account->id);

        if ($role->managesTeam() || ($role->managesDomains() && ! $current->managesDomains())) {
            $this->alerts->memberRoleChanged($account, $by, $member, $role);
        }

        return null;
    }

    /**
     * Removes a member, or lets a member leave. Leaving is never delayed.
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function remove(Account $account, User $by, User $member): ?DelayedChange
    {
        if ($by->id !== $member->id) {
            $this->guardOwner($account, $by);
        }

        $current = $member->roleIn($account);

        if ($current === null) {
            throw new ClientAreaProblem(__(':name is not in this account.', ['name' => $member->name]));
        }

        if ($current === AccountRole::Owner && $this->owners($account) === 1) {
            throw new ClientAreaProblem(__('An account needs at least one owner. Make someone else an owner first.'));
        }

        if ($by->id !== $member->id && $this->delay->applies($account)) {
            return $this->delay->hold($account, null, $by, DelayedChangeKind::RemoveMember, ['member' => $member->id]);
        }

        $account->users()->detach($member->id);

        Audit::record($by->id === $member->id ? 'account.member_left' : 'account.member_removed', $by, ['member' => $member->id], $account->id);

        return null;
    }

    private function owners(Account $account): int
    {
        return $account->users()->wherePivot('role', AccountRole::Owner->value)->count();
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guardOwner(Account $account, User $by): void
    {
        if ($by->roleIn($account)?->managesTeam() !== true) {
            throw new ClientAreaProblem(__('Only the account’s owners can change who is in it.'));
        }
    }
}
