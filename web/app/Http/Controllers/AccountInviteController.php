<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Invitations\Invitations;
use App\Privacy\Period;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Account → Invite others (P71): the account's link and what has come of it, in numbers.
 */
class AccountInviteController
{
    use UsesCurrentAccount;

    public function __invoke(Request $request, Invitations $invitations): View
    {
        abort_unless($invitations->offered(), 404);
        $account = $this->currentAccount($request);

        return view('account.invite', [
            'link' => $invitations->link($account),
            'terms' => $invitations->terms(),
            'numbers' => $invitations->numbers($account),
            'hold' => Period::days(config()->integer('northname.invitations.hold_days')),
        ]);
    }
}
