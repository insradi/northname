<?php

namespace App\Api\Resources;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemDiscount;

/**
 * An order (Shapes: Order). That a person looks at it first is said, why isn't (P47).
 */
final class OrderResource
{
    /**
     * @return array<string, mixed>
     */
    public static function of(Order $order): array
    {
        $order->loadMissing('items.discounts');

        return [
            'id' => (string) $order->getAttribute('uuid'),
            'number' => Order::numberFrom((string) $order->getAttribute('uuid')),
            'status' => $order->status->value,
            'being_checked' => $order->getAttribute('paid_at') !== null && $order->awaitsReview(),
            'total_cents' => $order->total_cents,
            'discount_cents' => (int) $order->discount_cents,
            'currency' => (string) $order->getAttribute('currency'),
            'contact_id' => $order->getAttribute('contact_id'),
            'placed_at' => Moment::of($order->getAttribute('placed_at')),
            'paid_at' => Moment::of($order->getAttribute('paid_at')),
            'items' => $order->items->sortBy('id')->map(fn (OrderItem $item): array => [
                'type' => $item->type->value,
                'domain' => $item->domain_name,
                'years' => $item->years,
                'price_cents' => (int) $item->amount_cents,
                'discount_cents' => (int) $item->discount_cents,
                'promo_codes' => $item->discounts->map(fn (OrderItemDiscount $discount): string => $discount->code)->values()->all(),
                'status' => $item->status->value,
            ])->values()->all(),
        ];
    }
}
