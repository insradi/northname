<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\VatScheme;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Issued only when an order is paid; numbers are gap-free per series (P35).
 *
 * Larastan reads casts as strings, so the columns app code works with are declared here.
 *
 * @property string $full_number
 * @property string $currency
 * @property string $locale
 * @property int $subtotal_cents
 * @property int $vat_cents
 * @property int $total_cents
 * @property InvoiceStatus $status
 * @property VatScheme $vat_scheme
 * @property array<string, mixed>|null $seller
 * @property array<string, mixed>|null $buyer
 * @property array<string, mixed>|null $vat_evidence
 * @property Carbon|null $issued_at
 */
#[Fillable([
    'account_id', 'order_id', 'payment_id', 'series', 'number', 'full_number', 'status', 'currency',
    'subtotal_cents', 'vat_cents', 'total_cents', 'vat_scheme', 'vat_evidence', 'seller', 'buyer', 'locale', 'issued_at',
])]
class Invoice extends Model
{
    /** Invoices are linked by their number, never by a database id. */
    public function getRouteKeyName(): string
    {
        return 'full_number';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'vat_scheme' => VatScheme::class,
            'number' => 'integer',
            'subtotal_cents' => 'integer',
            'vat_cents' => 'integer',
            'total_cents' => 'integer',
            'vat_evidence' => 'array',
            'seller' => 'array',
            'buyer' => 'array',
            'issued_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    /**
     * @return HasMany<CreditNote, $this>
     */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }
}
