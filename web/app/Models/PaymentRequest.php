<?php

namespace App\Models;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property PaymentGateway $gateway
 * @property PaymentRequestStatus $status
 */
#[Fillable([
    'account_id', 'order_id', 'gateway', 'status', 'amount_cents', 'currency', 'gateway_currency',
    'gateway_amount_minor', 'exchange_rate', 'reference', 'expires_at', 'paid_at',
])]
class PaymentRequest extends Model
{
    use HasUuids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gateway' => PaymentGateway::class,
            'status' => PaymentRequestStatus::class,
            'amount_cents' => 'integer',
            'gateway_amount_minor' => 'integer',
            'exchange_rate' => 'decimal:8',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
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
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
