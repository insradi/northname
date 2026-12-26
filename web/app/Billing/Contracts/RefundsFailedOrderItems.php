<?php

namespace App\Billing\Contracts;

use App\Models\OrderItem;

interface RefundsFailedOrderItems
{
    /**
     * Credit the customer's account for an order item that could not be delivered. Called inside the
     * transaction that marks the item failed, once per item.
     */
    public function refundToCredit(OrderItem $item, string $reason): void;
}
