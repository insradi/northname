<?php

namespace App\Models;

use App\Enums\OrderItemType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property OrderItemType $type
 * @property ?string $domain_name
 * @property ?int $years
 * @property int $price_cents Price shown when the item was added
 * @property ?string $transfer_code The code a domain moves to us with (P66)
 */
#[Fillable(['cart_id', 'type', 'tld_id', 'domain_name', 'years', 'price_cents', 'currency', 'transfer_code'])]
#[Hidden(['transfer_code'])]
class CartItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => OrderItemType::class,
            'years' => 'integer',
            'price_cents' => 'integer',
            'transfer_code' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<Cart, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    /**
     * @return BelongsTo<Tld, $this>
     */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class);
    }
}
