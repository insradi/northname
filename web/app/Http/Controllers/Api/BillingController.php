<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Reply;
use App\Api\Resources\BillingResource;
use App\Billing\Invoices\InvoicePdf;
use App\Enums\ApiErrorCode;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Credit and invoices through the customer API (P74). Read only: money is added in the client area.
 */
class BillingController
{
    public function credit(ApiCall $call): JsonResponse
    {
        return Reply::with(['balance_cents' => $call->account->creditBalanceCents(), 'currency' => 'EUR']);
    }

    public function entries(ApiCall $call): JsonResponse
    {
        return Reply::page($call, $call->account->ledgerEntries()->with('order')->orderByDesc('id'), BillingResource::entry(...));
    }

    public function invoices(ApiCall $call): JsonResponse
    {
        return Reply::page($call, $call->account->invoices()->with(['order', 'lines'])->orderByDesc('id'), BillingResource::invoice(...));
    }

    public function invoice(ApiCall $call, string $invoice): JsonResponse
    {
        return Reply::with(BillingResource::invoice($this->find($call, $invoice)));
    }

    public function pdf(ApiCall $call, string $invoice, InvoicePdf $pdf): Response
    {
        $found = $this->find($call, $invoice);

        return response($pdf->render($found), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->fileName($found).'"',
        ]);
    }

    private function find(ApiCall $call, string $number): Invoice
    {
        return $call->account->invoices()->where('full_number', $number)->first()
            ?? throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such invoice in this account.');
    }
}
