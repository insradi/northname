<?php

namespace App\Http\Controllers;

use App\Billing\BonusCredit;
use App\Billing\CreditTopUps;
use App\Checkout\CheckoutProblem;
use App\Checkout\PaymentMethods;
use App\Enums\PaymentGateway;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Account credit (P31, page from P40): the balance, its history, and adding credit. Only owners and billing members
 * add credit; everyone in the account sees the balance.
 */
class AccountCreditController
{
    use UsesCurrentAccount;

    public function index(Request $request, PaymentMethods $methods, BonusCredit $bonus): View
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);

        return view('account.credit', [
            'balance' => $account->creditBalanceCents(),
            'bonus' => $bonus->left($account),
            'entries' => $account->ledgerEntries()->latest('id')->paginate(config()->integer('northname.client_area.per_page')),
            'topUpMethods' => $methods->forTopUp(),
            'canTopUp' => $user->roleIn($account)?->managesMoney() === true,
        ]);
    }

    public function store(Request $request, CreditTopUps $topUps, PaymentMethods $methods): RedirectResponse
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);

        if ($user->roleIn($account)?->managesMoney() !== true) {
            throw ValidationException::withMessages(['amount' => __('Only the account’s owners and billing members can do this.')]);
        }

        $data = $request->validate([
            // Euros as people type them: 25, 25.50 or 25,50.
            'amount' => ['required', 'string', 'regex:/^\d{1,6}([.,]\d{1,2})?$/'],
            'gateway' => ['required', Rule::in(array_keys($methods->forTopUp()))],
        ], [
            'amount.regex' => __('Enter the amount in euros, for example 25 or 25,50.'),
            'gateway.required' => __('Choose a payment method.'),
        ]);

        $cents = (int) round((float) str_replace(',', '.', (string) $data['amount']) * 100);

        try {
            $order = $topUps->start($account, $user, $cents, PaymentGateway::from((string) $data['gateway']));
        } catch (CheckoutProblem $problem) {
            throw ValidationException::withMessages(['amount' => $problem->getMessage()]);
        }

        return redirect()->route('account.orders.show', $order->uuid);
    }
}
