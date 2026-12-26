<?php

namespace App\Http\Controllers;

use App\Invitations\Invitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A customer's link for bringing others (P71): it leads to the front page, where a line says what there is to get for opening an
 * account. A link that is nobody's leads there too, without a word.
 */
class InvitationController
{
    public function __invoke(Request $request, string $code, Invitations $invitations): RedirectResponse
    {
        // Whoever is signed in has an account already.
        if ($request->user() === null && $invitations->offered() && $invitations->inviter($code) !== null) {
            $request->session()->put(Invitations::SESSION_KEY, mb_strtoupper($code));
        }

        return redirect()->route('root');
    }
}
