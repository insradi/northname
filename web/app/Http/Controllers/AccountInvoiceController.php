<?php

namespace App\Http\Controllers;

use App\Billing\Invoices\InvoicePdf;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\Invoice;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A customer's invoices and their PDFs (P35): the list for the account they are working in (P40).
 */
class AccountInvoiceController
{
    use UsesCurrentAccount;

    public function index(Request $request): View
    {
        $invoices = $this->currentAccount($request)
            ->invoices()
            ->with('creditNotes')
            ->latest('issued_at')
            ->paginate(config()->integer('northname.client_area.per_page'));

        return view('account.invoices', ['invoices' => $invoices]);
    }

    public function download(Request $request, Invoice $invoice, InvoicePdf $pdf): Response
    {
        $user = $this->customer($request);

        // Only members of the account the invoice belongs to; a 404 so numbers can't be probed.
        abort_unless($user->accounts()->whereKey($invoice->account_id)->exists(), 404);

        return response($pdf->render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->fileName($invoice).'"',
        ]);
    }
}
