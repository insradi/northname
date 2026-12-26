<?php

namespace App\Billing\Invoices;

use App\Models\Invoice;
use App\Support\Localization\Locales;
use App\Support\Pdf;
use Illuminate\Support\Facades\View;

/**
 * The invoice as a PDF (P35), in the language the customer ordered in. Built from the invoice's own stored data, so
 * a document issued years ago still prints exactly as it was, whatever the prices or the seller's details are today.
 */
class InvoicePdf
{
    public function render(Invoice $invoice): string
    {
        $locale = Locales::supportedOrNull((string) $invoice->locale) ?? Locales::default();

        $previous = app()->getLocale();
        Locales::apply($locale);

        try {
            $html = View::make('billing.invoice', [
                'invoice' => $invoice->load(['lines', 'creditNotes']),
                'logo' => resource_path('brand/invoice-logo.png'),
                'fonts' => resource_path('brand/fonts'),
            ])->render();
        } finally {
            Locales::apply($previous);
        }

        return Pdf::fromHtml($html);
    }

    public function fileName(Invoice $invoice): string
    {
        return $invoice->full_number.'.pdf';
    }
}
