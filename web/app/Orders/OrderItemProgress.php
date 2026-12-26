<?php

namespace App\Orders;

use App\Billing\Contracts\RefundsFailedOrderItems;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Models\OrderItem;
use App\Notifications\OrderFinished;
use App\Promotions\Discounts;
use Illuminate\Support\Facades\DB;

/**
 * Order item delivery results, with the refund hook on failure and the order's status kept in step.
 */
class OrderItemProgress
{
    public function __construct(
        private readonly RefundsFailedOrderItems $refunds,
        private readonly Discounts $discounts,
    ) {}

    public function completed(OrderItem $item): void
    {
        if ($item->status === OrderItemStatus::Completed) {
            return;
        }

        $item->update(['status' => OrderItemStatus::Completed, 'transfer_code' => null]);
        $this->discounts->keep($item);
        $this->orderMoved($item);
    }

    /**
     * Marks the item failed and refunds it to account credit, once.
     */
    public function failed(OrderItem $item, string $reason): void
    {
        $settled = [OrderItemStatus::Completed, OrderItemStatus::Failed, OrderItemStatus::Refunded, OrderItemStatus::Cancelled];

        if (in_array($item->status, $settled, true)) {
            return;
        }

        $item->update(['status' => OrderItemStatus::Failed, 'transfer_code' => null]);
        $this->refunds->refundToCredit($item, $reason);
        $this->orderMoved($item);
    }

    /**
     * The order's status follows its items. With the last of them the customer hears how it ended (P66). An order that
     * nobody placed is a renewal we made by ourselves, which has an email of its own (P42).
     */
    private function orderMoved(OrderItem $item): void
    {
        $order = $item->order()->first();

        if ($order === null) {
            return;
        }

        $before = $order->status;
        $order->refreshFulfilmentStatus();

        // Nothing delivered, and each refund has been emailed: one more email would say nothing new.
        $untold = $order->status === OrderStatus::Failed && $order->items()->where('amount_cents', 0)->exists();

        if ($order->status !== $before && ($untold || in_array($order->status, [OrderStatus::Completed, OrderStatus::PartiallyFailed], true))) {
            $customer = $order->user()->first();
            DB::afterCommit(fn () => $customer?->notify(new OrderFinished($order)));
        }
    }

    /**
     * Whether the customer hears of this item with its order: it was the last one, and somebody placed the order.
     */
    public static function isToldWithOrder(?OrderItem $item): bool
    {
        $order = $item?->order()->first();

        return $order !== null
            && ! in_array($order->status, [OrderStatus::PendingPayment, OrderStatus::Paid, OrderStatus::Provisioning], true)
            && $order->user()->exists();
    }
}
