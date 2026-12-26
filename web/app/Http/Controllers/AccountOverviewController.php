<?php

namespace App\Http\Controllers;

use App\ClientArea\CurrentAccount;
use App\Enums\DomainStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\CustomerNotice;
use App\Portfolio\DomainMoves;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The first page of the client area (P40): what needs attention in the account the customer is working in, and the
 * switch between accounts for someone who belongs to more than one.
 */
class AccountOverviewController
{
    use UsesCurrentAccount;

    public function show(Request $request): View
    {
        $account = $this->currentAccount($request);
        $soon = now()->addDays(config()->integer('northname.client_area.expiring_days'));

        return view('account.overview', [
            'account' => $account,
            'domains' => $account->domains()->whereIn('status', AccountDomainController::CURRENT)->count(),
            'expiring' => $account->domains()
                ->whereIn('status', [DomainStatus::Active->value, DomainStatus::Expired->value, DomainStatus::Redemption->value])
                ->where('expires_at', '<=', $soon)
                ->orderBy('expires_at')
                ->limit(5)
                ->get(),
            'waiting' => $account->orders()->where('status', OrderStatus::PendingPayment->value)->latest('id')->limit(5)->get(),
            'recent' => $account->orders()->latest('id')->limit(5)->get(),
            'credit' => $account->creditBalanceCents(),
            // Domains somebody wants to give this person (P66): perhaps the reason why they have just made an account.
            'offers' => DomainMoves::offeredTo($this->customer($request))->get(),
            // What the account was told by email (P56), for whoever deleted it or never got it.
            'notices' => CustomerNotice::query()
                ->whereHas('deliveries', fn ($delivery) => $delivery->where('account_id', $account->id))
                ->latest('started_at')
                ->limit(config()->integer('northname.notices.shown_in_account'))
                ->get(),
        ]);
    }

    public function switch(Request $request, CurrentAccount $current): RedirectResponse
    {
        $user = $this->customer($request);
        $data = $request->validate(['account' => ['required', 'integer']]);
        $account = $user->accounts()->whereKey((int) $data['account'])->first();

        abort_unless($account !== null, 404);

        $current->switchTo($user, $account);

        return redirect()->route('account')->with('status', __('You are now working in :account.', ['account' => $account->name]));
    }
}
