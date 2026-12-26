<?php

namespace App\ClientArea;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The account a customer is working in (P40). Most customers have one, the personal account made when they
 * registered; someone added to a team belongs to several and switches between them. The choice lives in the session.
 * The cart, checkout, account credit, billing details and every client-area page use this account.
 */
class CurrentAccount
{
    public const SESSION_KEY = 'account_id';

    /**
     * The account chosen this session while the user still belongs to it, otherwise one they own, otherwise any they
     * belong to. Null for staff, who never use the client area.
     *
     * A customer who is in no account at all (removed from the only one they were in) gets a new personal account,
     * as at registration, so every customer always has somewhere to work.
     */
    public function for(User $user): ?Account
    {
        if ($user->is_staff) {
            return null;
        }

        $chosen = session(self::SESSION_KEY);

        if (is_int($chosen)) {
            $account = $user->accounts()->whereKey($chosen)->first();

            if ($account !== null) {
                return $account;
            }
        }

        return $user->accounts()->wherePivot('role', AccountRole::Owner->value)->orderBy('accounts.id')->first()
            ?? $user->accounts()->orderBy('accounts.id')->first()
            ?? $this->personalAccount($user);
    }

    public function switchTo(User $user, Account $account): void
    {
        if ($user->roleIn($account) === null) {
            throw new LogicException('Only a member can work in an account.');
        }

        session([self::SESSION_KEY => $account->id]);
    }

    /**
     * Works in the account that a page belongs to, and says so when it is another one than before (P51): somebody can add you to an
     * account of theirs and send you a link to it, and what you order after that is theirs.
     */
    public function open(User $user, Account $account): void
    {
        if ($this->for($user)?->id === $account->id) {
            return;
        }

        $this->switchTo($user, $account);

        if (request()->isMethod('GET')) {
            session()->now('status', __('You are now working in :account.', ['account' => $account->name]));
        }
    }

    private function personalAccount(User $user): Account
    {
        return DB::transaction(function () use ($user): Account {
            // The user's row is the lock, so two requests at once can't both create an account.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $existing = $user->accounts()->orderBy('accounts.id')->first();

            if ($existing !== null) {
                return $existing;
            }

            $account = Account::create(['name' => $user->name]);
            $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);

            Audit::record('account.created', $user, ['reason' => 'no_account_left'], $account->id);

            return $account;
        });
    }
}
