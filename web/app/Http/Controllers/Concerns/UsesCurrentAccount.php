<?php

namespace App\Http\Controllers\Concerns;

use App\ClientArea\CurrentAccount;
use App\Models\Account;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The signed-in customer and the account they are working in (P40), for client-area controllers.
 */
trait UsesCurrentAccount
{
    protected function customer(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && ! $user->is_staff, 403);

        return $user;
    }

    protected function currentAccount(Request $request): Account
    {
        $account = app(CurrentAccount::class)->for($this->customer($request));

        abort_unless($account instanceof Account, 403);

        return $account;
    }

    /**
     * A domain in one of the customer's accounts. Opening one from another of their accounts switches to that
     * account, so the page and its actions work in the account the domain belongs to.
     */
    protected function own(Request $request, Domain $domain): Account
    {
        return $this->memberOf($request, $domain->account_id);
    }

    /**
     * One of the customer's accounts, which becomes the one they work in.
     */
    protected function memberOf(Request $request, int $accountId): Account
    {
        $user = $this->customer($request);
        $account = $user->accounts()->whereKey($accountId)->first();

        // Only members; a 404 so what other accounts have can't be probed.
        abort_unless($account !== null, 404);

        app(CurrentAccount::class)->open($user, $account);

        return $account;
    }
}
