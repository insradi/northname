<?php

namespace App\Models;

use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property OrderItemType $type
 * @property OrderItemStatus $status
 * @property int $amount_cents What the customer pays for it
 * @property int $discount_cents What promo codes have taken off that amount already (P71)
 * @property ?string $transfer_code The code a domain moves to us with (P66), until the transfer starts or the order is over
 */
#[Fillable(['order_id', 'type', 'tld_id', 'domain_id', 'domain_name', 'years', 'discount_cents', 'amount_cents', 'cost_cents', 'status', 'transfer_code'])]
#[Hidden(['transfer_code'])]
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => OrderItemType::class,
            'status' => OrderItemStatus::class,
            'years' => 'integer',
            'discount_cents' => 'integer',
            'amount_cents' => 'integer',
            'cost_cents' => 'integer',
            'transfer_code' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Tld, $this>
     */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class);
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * What each promo code took off it (P71).
     *
     * @return HasMany<OrderItemDiscount, $this>
     */
    public function discounts(): HasMany
    {
        return $this->hasMany(OrderItemDiscount::class);
    }

    /**
     * @return HasMany<RegistryOperation, $this>
     */
    public function registryOperations(): HasMany
    {
        return $this->hasMany(RegistryOperation::class);
    }
}
