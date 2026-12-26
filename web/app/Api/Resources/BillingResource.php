<?php

namespace App\Api\Resources;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;

/**
 * Money (Shapes: Invoice, LedgerEntry, Payment, Refund). Never where a payment came from, nor what staff wrote about a refund.
 */
final class BillingResource
{
    /**
     * @return array<string, mixed>
     */
    public static function invoice(Invoice $invoice): array
    {
        return [
            'number' => $invoice->full_number,
            'status' => $invoice->status->value,
            'issued_at' => Moment::of($invoice->issued_at),
            'subtotal_cents' => $invoice->subtotal_cents,
            'vat_cents' => $invoice->vat_cents,
            'total_cents' => $invoice->total_cents,
            'currency' => $invoice->currency,
            'order_id' => self::order($invoice->order),
            'lines' => $invoice->lines->map(fn (InvoiceLine $line): array => [
                'description' => (string) $line->description,
                'quantity' => $line->quantity,
                'unit_price_cents' => $line->unit_price_cents,
                'vat_percent' => $line->vat_rate_bp / 100,
                'vat_cents' => $line->vat_cents,
                'total_cents' => $line->total_cents,
            ])->values()->all(),
            'pdf_url' => route('api.v1.downloadInvoice', ['invoice' => $invoice->full_number]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function entry(LedgerEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'at' => Moment::of($entry->getAttribute('created_at')),
            'type' => $entry->getAttribute('type')->value,
            'amount_cents' => $entry->amount_cents,
            'balance_cents' => $entry->balance_after_cents,
            'currency' => (string) $entry->getAttribute('currency'),
            'description' => (string) $entry->getAttribute('description'),
            'order_id' => self::order($entry->order),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function payment(Payment $payment): array
    {
        return [
            'id' => (string) $payment->getAttribute('uuid'),
            'method' => $payment->gateway->value,
            'amount_cents' => $payment->amount_cents,
            'currency' => (string) $payment->getAttribute('currency'),
            'received_at' => Moment::of($payment->getAttribute('received_at')),
            'order_id' => self::order($payment->paymentRequest?->order),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function refund(Refund $refund): array
    {
        return [
            'id' => (string) $refund->getAttribute('uuid'),
            'method' => $refund->method->value,
            'amount_cents' => $refund->amount_cents,
            'currency' => (string) $refund->getAttribute('currency'),
            'completed_at' => Moment::of($refund->getAttribute('processed_at')),
            'order_id' => self::order($refund->orderItem->order ?? $refund->payment?->paymentRequest?->order),
        ];
    }

    private static function order(?Order $order): ?string
    {
        return $order === null ? null : (string) $order->getAttribute('uuid');
    }
}
