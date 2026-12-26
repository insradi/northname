<?php

namespace App\Billing\Invoices;

use App\Billing\Contracts\IssuesInvoices;
use App\Billing\Vat\VatDecision;
use App\Billing\Vat\VatEngine;
use App\Enums\InvoiceStatus;
use App\Enums\OrderItemType;
use App\Enums\VatScheme;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Settings\Groups\BillingSettings;
use App\Support\Audit;
use App\Support\Brand;
use App\Support\Localization\LocaleFormat;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Invoices and credit notes (P35). An invoice exists only for a paid order, with a gap-free number, the seller's and
 * the customer's details as they were that day, and the VAT decision with its evidence. Nothing is ever edited
 * afterwards: a correction is a credit note.
 */
class InvoiceIssuer implements IssuesInvoices
{
    public const INVOICE_SERIES = 'NN';

    public const CREDIT_NOTE_SERIES = 'CN';

    public function __construct(
        private readonly NumberSequence $numbers,
        private readonly VatEngine $vat,
        private readonly BillingSettings $settings,
    ) {}

    public function issueFor(Order $order, Payment $payment): void
    {
        // Without the seller's details there is nothing lawful to print. The payment and the registration go ahead;
        // staff are told, and the invoice is issued once the details are in Settings (P52 checks this before launch).
        $missing = $this->settings->missingRequired('Seller');

        if ($missing !== []) {
            $this->warnStaff($order, $missing);

            return;
        }

        DB::transaction(function () use ($order, $payment): void {
            // One invoice per order: a second payment (a late one, or a top-up of a part payment) doesn't make one.
            if (Invoice::query()->where('order_id', $order->id)->lockForUpdate()->exists()) {
                return;
            }

            $decision = $this->vat->forOrder($order);
            $items = $order->items()->with('tld')->orderBy('id')->get();
            $number = $this->numbers->next(self::INVOICE_SERIES);

            $invoice = Invoice::create([
                'account_id' => $order->account_id,
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'series' => self::INVOICE_SERIES,
                'number' => $number,
                'full_number' => $this->numbers->format(self::INVOICE_SERIES, $number),
                'status' => InvoiceStatus::Issued,
                'currency' => 'EUR',
                'subtotal_cents' => 0,
                'vat_cents' => 0,
                'total_cents' => 0,
                'vat_scheme' => $decision->scheme,
                'vat_evidence' => $decision->evidence,
                'seller' => $this->seller(),
                'buyer' => $this->buyer($order),
                // An order nobody placed (an automatic renewal, P42) is invoiced in the first owner's language.
                'locale' => ($order->user ?? $order->account()->first()?->firstOwner())?->preferredLocale() ?? 'en',
                'issued_at' => now(),
            ]);

            $subtotal = 0;
            $vatTotal = 0;

            foreach ($items as $item) {
                // Order totals include VAT when it is charged, so the net amount is worked back out of them.
                $gross = $item->amount_cents;
                $net = $decision->rateBp === 0 ? $gross : (int) round($gross * 10000 / (10000 + $decision->rateBp));
                $vat = $gross - $net;

                $invoice->lines()->create([
                    'order_item_id' => $item->id,
                    'description' => mb_substr($this->describe($item).$this->discount($item), 0, 255),
                    'quantity' => 1,
                    'unit_price_cents' => $net,
                    'vat_rate_bp' => $decision->rateBp,
                    'vat_cents' => $vat,
                    'total_cents' => $gross,
                ]);

                $subtotal += $net;
                $vatTotal += $vat;
            }

            $invoice->update([
                'subtotal_cents' => $subtotal,
                'vat_cents' => $vatTotal,
                'total_cents' => $subtotal + $vatTotal,
            ]);

            Audit::record('invoice.issued', null, [
                'invoice' => $invoice->full_number,
                'order' => $order->uuid,
                'total_cents' => $invoice->total_cents,
                'vat_scheme' => $decision->scheme->value,
            ], $order->account_id);
        });
    }

    /**
     * Money that leaves Northname — back to the payment method, or by bank transfer — is a credit note against the
     * order's invoice. A refund to account credit is not: the money stays here until it is spent or withdrawn, and a
     * withdrawal pays out credit that was never invoiced as a sale.
     */
    public function creditNoteFor(Refund $refund): void
    {
        if (! $refund->method->needsCreditNote()) {
            return;
        }

        DB::transaction(function () use ($refund): void {
            if (CreditNote::query()->where('refund_id', $refund->id)->lockForUpdate()->exists()) {
                return;
            }

            $invoice = $this->invoiceForRefund($refund);

            if ($invoice === null) {
                Audit::record('credit_note.no_invoice', null, [
                    'refund' => $refund->uuid,
                    'amount_cents' => $refund->amount_cents,
                ], $refund->account_id);

                return;
            }

            $rateBp = (int) ($invoice->lines()->value('vat_rate_bp') ?? 0);
            $gross = $refund->amount_cents;
            $net = $rateBp === 0 ? $gross : (int) round($gross * 10000 / (10000 + $rateBp));
            $number = $this->numbers->next(self::CREDIT_NOTE_SERIES);

            $note = CreditNote::create([
                'invoice_id' => $invoice->id,
                'refund_id' => $refund->id,
                'series' => self::CREDIT_NOTE_SERIES,
                'number' => $number,
                'full_number' => $this->numbers->format(self::CREDIT_NOTE_SERIES, $number),
                'amount_cents' => $net,
                'vat_cents' => $gross - $net,
                'reason' => (string) ($refund->reason ?? __('Refund')),
                'issued_at' => now(),
            ]);

            $refunded = (int) $invoice->creditNotes()->sum(DB::raw('amount_cents + vat_cents'));

            $invoice->update([
                'status' => $refunded >= $invoice->total_cents ? InvoiceStatus::Credited : InvoiceStatus::PartiallyCredited,
            ]);

            Audit::record('credit_note.issued', null, [
                'credit_note' => $note->full_number,
                'invoice' => $invoice->full_number,
                'amount_cents' => $gross,
            ], $refund->account_id);
        });
    }

    /**
     * @param  list<string>  $missing
     */
    private function warnStaff(Order $order, array $missing): void
    {
        Audit::record('invoice.not_issued', null, [
            'order' => $order->uuid,
            'missing_settings' => $missing,
        ], $order->account_id);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()
                ->danger()
                ->title('An order was paid but could not be invoiced')
                ->body(sprintf('Order %s has no invoice: %s missing in Settings → Billing. Fill them in; invoices are issued from then on.', OrderPlaced::number($order), implode(', ', $missing)))
                ->sendToDatabase($staff);
        }
    }

    private function invoiceForRefund(Refund $refund): ?Invoice
    {
        $item = $refund->orderItem()->first();
        $orderId = $item === null
            ? $refund->payment()->first()?->paymentRequest()->first()?->order_id
            : $item->order_id;

        return $orderId === null ? null : Invoice::query()->where('order_id', $orderId)->first();
    }

    /**
     * What promo codes took off the line (P71). The amounts beside it are what is left.
     */
    private function discount(OrderItem $item): string
    {
        return $item->discount_cents === 0 ? '' : ' '.__('(:amount off with :codes)', [
            'amount' => LocaleFormat::money($item->discount_cents),
            'codes' => $item->discounts()->orderBy('id')->pluck('code')->implode(', '),
        ]);
    }

    private function describe(OrderItem $item): string
    {
        if ($item->type === OrderItemType::CreditTopUp) {
            return __('Account credit');
        }

        $years = $item->years ?? 1;
        $domain = LocaleFormat::domain((string) $item->domain_name);

        // A .fi or .ax domain keeps its expiry date when it changes registrars (P66).
        if ($item->type === OrderItemType::Transfer && $item->years === null) {
            return __(':domain — transfer to :brand', ['domain' => $domain]);
        }

        return match ($item->type) {
            OrderItemType::Register => __(':domain — registration, :years', ['domain' => $domain, 'years' => trans_choice(':count year|:count years', $years, ['count' => $years])]),
            OrderItemType::Renew => __(':domain — renewal, :years', ['domain' => $domain, 'years' => trans_choice(':count year|:count years', $years, ['count' => $years])]),
            OrderItemType::Transfer => __(':domain — transfer to :brand, :years', ['domain' => $domain, 'years' => trans_choice(':count year|:count years', $years, ['count' => $years])]),
            // The registry's restore fee and a year's renewal (P42).
            default => __(':domain — restore from redemption, with :years', ['domain' => $domain, 'years' => trans_choice(':count year|:count years', $years, ['count' => $years])]),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function seller(): array
    {
        return array_filter([
            'name' => $this->settings->sellerName(),
            'address' => $this->settings->sellerAddress(),
            'email' => $this->settings->sellerEmail(),
            'business_id' => $this->settings->sellerBusinessId(),
            'vat_id' => $this->settings->sellerVatId(),
            'country' => Brand::country(),
            'footer' => $this->settings->invoiceFooter(),
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return array<string, mixed>
     */
    private function buyer(Order $order): array
    {
        $contact = $order->contact()->first();
        $account = $order->account()->first();

        return array_filter([
            'account' => $account?->name,
            'name' => $contact?->displayName(),
            'organization' => $contact?->organization,
            'address_line1' => $contact?->address_line1,
            'address_line2' => $contact?->address_line2,
            'postal_code' => $contact?->postal_code,
            'city' => $contact?->city,
            'state' => $contact?->state,
            'country' => $contact?->country_code,
            'email' => $contact === null ? $order->user?->email : $contact->email,
            'vat_id' => $account?->getAttribute('vat_id'),
            // Kept with the invoice so an e-invoice can be rebuilt exactly as it was sent (P35).
            'einvoice_address' => $account?->getAttribute('einvoice_address'),
            'einvoice_operator' => $account?->getAttribute('einvoice_operator'),
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * The wording for the VAT scheme, for the PDF and the e-invoice.
     */
    public static function wordingFor(VatScheme $scheme): ?string
    {
        return (new VatDecision($scheme, 0, Brand::country()))->wording();
    }
}
