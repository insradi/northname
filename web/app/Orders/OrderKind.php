<?php

namespace App\Orders;

use App\Enums\OrderItemType;
use App\Models\Order;
use App\Models\OrderItem;

/**
 * What an order is for, as its emails put it: several domains of one kind read as that kind, different kinds as an order.
 */
enum OrderKind
{
    case TopUp;
    case Register;
    case Renew;
    case Restore;
    case Transfer;
    case Mixed;

    public static function of(Order $order): self
    {
        $types = $order->items()->get(['id', 'type'])->map(fn (OrderItem $item): OrderItemType => $item->type)->unique()->values();

        if ($types->contains(OrderItemType::CreditTopUp)) {
            return self::TopUp;
        }

        if ($types->count() !== 1) {
            return self::Mixed;
        }

        return match ($types->first()) {
            OrderItemType::Renew => self::Renew,
            OrderItemType::Restore => self::Restore,
            OrderItemType::Transfer => self::Transfer,
            default => self::Register,
        };
    }
}
