<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\HolderDetails;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\Contact;
use App\Models\DataConfirmation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Account → Holder details (P53): what the registries have about the holders of the account's domains, correcting the
 * address and phone, and confirming them once a year.
 */
class AccountHolderController
{
    use UsesCurrentAccount;

    public function index(Request $request, HolderDetails $details): View
    {
        $user = $this->customer($request);
        $account = $this->currentAccount($request);

        return view('account.holders', [
            'holders' => $details->holders($account),
            'canEdit' => $user->roleIn($account)?->managesTeam() ?? false,
            'lastConfirmed' => DataConfirmation::query()->where('account_id', $account->id)->whereNotNull('confirmed_at')->latest('confirmed_at')->value('confirmed_at'),
        ]);
    }

    public function confirm(Request $request, HolderDetails $details): RedirectResponse
    {
        $user = $this->customer($request);
        $account = $this->currentAccount($request);

        if (! ($user->roleIn($account)?->managesTeam() ?? false)) {
            throw ValidationException::withMessages(['confirm' => __('Only the account’s owners can do this.')])->errorBag('holder');
        }

        $details->confirm($account, $user);

        return redirect()->route('account.holders')->with('status', __('Thank you. The holder details are confirmed.'));
    }

    public function update(Request $request, Contact $contact, HolderDetails $details): RedirectResponse
    {
        $user = $this->customer($request);
        $account = $this->currentAccount($request);

        abort_unless($contact->account_id === $account->id, 404);

        // Each holder's form has its own error bag, so a mistake shows only where it was made.
        $bag = 'holder'.$contact->id;

        try {
            $queued = $details->correct($contact, $account, $user, $request->only(HolderDetails::CORRECTABLE));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['holder' => $problem->getMessage()])->errorBag($bag);
        } catch (ValidationException $invalid) {
            throw ValidationException::withMessages($invalid->errors())->errorBag($bag);
        }

        return redirect()->route('account.holders')->with('status', $queued === 0
            ? __('Nothing changed.')
            : __('The details are corrected, and the registries are being updated.'));
    }
}
