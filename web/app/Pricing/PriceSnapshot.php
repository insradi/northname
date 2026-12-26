<?php

namespace App\Pricing;

use App\Enums\OrderItemType;
use App\Enums\PriceAction;
use App\Models\CartItem;

/**
 * The price and cost to store on an order item when an order is placed (P30), and the price to show for a cart item
 * today. Cart items keep the price they were added at, so a change can be pointed out before checkout.
 */
class PriceSnapshot
{
    public function __construct(private readonly PriceQuoter $prices) {}

    public function forCartItem(CartItem $item): ?Quote
    {
        $tld = $item->tld;
        $action = self::actionFor($item->type);

        if ($tld === null || $action === null) {
            return null;
        }

        return $this->prices->quote($tld, $action, $item->years ?? 1);
    }

    public function hasChanged(CartItem $item): bool
    {
        $quote = $this->forCartItem($item);

        return $quote !== null && $quote->priceCents !== $item->price_cents;
    }

    public static function actionFor(OrderItemType $type): ?PriceAction
    {
        return match ($type) {
            OrderItemType::Register => PriceAction::Register,
            OrderItemType::Renew => PriceAction::Renew,
            OrderItemType::Transfer => PriceAction::Transfer,
            OrderItemType::Restore => PriceAction::Restore,
            OrderItemType::CreditTopUp => null,
        };
    }
}
