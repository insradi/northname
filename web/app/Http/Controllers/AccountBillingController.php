<?php

namespace App\Http\Controllers;

use App\Billing\Invoices\EInvoice;
use App\Billing\Vat\VatEngine;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The account's billing details (P35): the VAT ID invoices are made out to, and — only while e-invoicing is switched
 * on — where its e-invoices should go. Owners and billing members change them (P40).
 */
class AccountBillingController
{
    use UsesCurrentAccount;

    public function edit(Request $request, EInvoice $eInvoice): View
    {
        $account = $this->currentAccount($request);

        return view('account.billing', [
            'account' => $account,
            'eInvoicing' => $eInvoice->enabled(),
            'canEdit' => $this->customer($request)->roleIn($account)?->managesMoney() === true,
        ]);
    }

    public function update(Request $request, EInvoice $eInvoice, VatEngine $vat): RedirectResponse
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);

        if ($user->roleIn($account)?->managesMoney() !== true) {
            throw ValidationException::withMessages(['vat_id' => __('Only the account’s owners and billing members can do this.')]);
        }

        $data = $request->validate([
            'vat_id' => ['nullable', 'string', 'max:20'],
            'einvoice_address' => ['nullable', 'string', 'max:40'],
            'einvoice_operator' => ['nullable', 'string', 'max:40'],
        ]);

        $vatId = $vat->normalizeVatId($data['vat_id'] ?? null);

        if (filled($data['vat_id'] ?? null) && $vatId === null) {
            throw ValidationException::withMessages([
                'vat_id' => __('That does not look like an EU VAT ID. It starts with the country code, e.g. FI12345678.'),
            ]);
        }

        $attributes = ['vat_id' => $vatId];

        // Nothing about e-invoices exists for the customer while the switch is off, so nothing is saved either.
        if ($eInvoice->enabled()) {
            $attributes['einvoice_address'] = $data['einvoice_address'] ?? null;
            $attributes['einvoice_operator'] = $data['einvoice_operator'] ?? null;
        }

        $account->update($attributes);

        Audit::record('account.billing_details_updated', $user, [
            'vat_id' => $vatId,
        ], $account->id);

        return redirect()->route('account.billing')->with('status', __('Your billing details are saved.'));
    }
}
