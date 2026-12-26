<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\UsesCurrentAccount;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The customer's own name, email address and password (P40). The forms post to Fortify, which validates and saves
 * them (App\Actions\Fortify) and comes back here with its status message.
 */
class AccountProfileController
{
    use UsesCurrentAccount;

    public function edit(Request $request): View
    {
        return view('account.profile', ['user' => $this->customer($request)]);
    }
}
