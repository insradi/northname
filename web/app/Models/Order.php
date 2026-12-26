<?php

namespace App\Models;

use App\Enums\OrderItemStatus;
use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property OrderStatus $status
 * @property OrderRiskStatus $risk_status
 * @property int $risk_score
 * @property string|null $risk_ip
 * @property array<int, array{key: string, points: int, detail: string}>|null $risk_signals
 * @property int $total_cents
 * @property int $discount_cents What promo codes have taken off the total already (P71)
 * @property ?bool $whois_privacy Whether the holder of its new domains is hidden (P67); null when nobody was asked
 */
#[Fillable([
    'account_id', 'user_id', 'contact_id', 'whois_privacy', 'status', 'currency', 'discount_cents', 'subtotal_cents', 'vat_cents', 'total_cents',
    'placed_at', 'paid_at', 'expires_at', 'risk_score', 'risk_status', 'risk_signals', 'risk_ip', 'reviewed_by',
    'reviewed_at', 'review_note',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, HasUuids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The number customers and staff know an order by: the end of its ID, which is random. An ID starts with the time, so
     * all orders of the same minute start alike.
     */
    public static function numberFrom(string $uuid): string
    {
        return strtoupper(substr($uuid, -8));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'risk_status' => OrderRiskStatus::class,
            'risk_score' => 'integer',
            'risk_signals' => 'array',
            'whois_privacy' => 'boolean',
            'discount_cents' => 'integer',
            'subtotal_cents' => 'integer',
            'vat_cents' => 'integer',
            'total_cents' => 'integer',
            'placed_at' => 'datetime',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'reviewed_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The contact the order's domains are registered to (chosen at checkout).
     *
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /**
     * @return HasMany<OrderAgreement, $this>
     */
    public function agreements(): HasMany
    {
        return $this->hasMany(OrderAgreement::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<PaymentRequest, $this>
     */
    public function paymentRequests(): HasMany
    {
        return $this->hasMany(PaymentRequest::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * The staff member who approved or rejected the order after screening flagged it (P47).
     *
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Paid, but nothing is registered until a person has looked at it.
     */
    public function awaitsReview(): bool
    {
        return $this->risk_status->holdsFulfilment();
    }

    /**
     * Derive the order's status from its items once it's being delivered: still open → provisioning, all delivered
     * → completed, none delivered → failed, a mix → partially failed.
     */
    public function refreshFulfilmentStatus(): void
    {
        if (! in_array($this->status, [OrderStatus::Paid, OrderStatus::Provisioning, OrderStatus::PartiallyFailed], true)) {
            return;
        }

        $statuses = $this->items()->get(['id', 'status'])->map(fn (OrderItem $item): OrderItemStatus => $item->status);

        if ($statuses->isEmpty()) {
            return;
        }

        $open = $statuses->contains(fn (OrderItemStatus $status): bool => $status === OrderItemStatus::Pending || $status === OrderItemStatus::Provisioning);
        $delivered = $statuses->filter(fn (OrderItemStatus $status): bool => $status === OrderItemStatus::Completed)->count();

        $status = match (true) {
            $open => OrderStatus::Provisioning,
            $delivered === $statuses->count() => OrderStatus::Completed,
            $delivered === 0 => OrderStatus::Failed,
            default => OrderStatus::PartiallyFailed,
        };

        if ($status !== $this->status) {
            $this->update(['status' => $status]);
        }
    }
}
