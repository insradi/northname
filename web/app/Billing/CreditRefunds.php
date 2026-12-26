<?php

namespace App\Billing;

use App\Billing\Contracts\RefundsFailedOrderItems;
use App\Enums\LedgerEntryType;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Notifications\OrderItemRefunded;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A paid order item that could not be delivered goes back to the customer as account credit (P31): a completed refund
 * record, a ledger entry and an email. Once per item; refunds to the original payment method are P36.
 */
class CreditRefunds implements RefundsFailedOrderItems
{
    public function __construct(private readonly Ledger $ledger) {}

    public function refundToCredit(OrderItem $item, string $reason): void
    {
        // Read fresh: the item may carry an order loaded before it was paid.
        $order = $item->order()->first();

        // Nothing was paid for an unpaid order, and a free item has nothing to give back.
        if ($order === null || $order->paid_at === null || $item->amount_cents <= 0) {
            return;
        }

        DB::transaction(function () use ($item, $order, $reason): void {
            OrderItem::query()->whereKey($item->id)->lockForUpdate()->value('id');

            if (Refund::query()->where('order_item_id', $item->id)->exists()) {
                return;
            }

            $payment = Payment::query()
                ->whereHas('paymentRequest', fn ($query) => $query->where('order_id', $order->id))
                ->where('status', PaymentStatus::Completed->value)
                ->latest('id')
                ->first();

            $refund = Refund::create([
                'account_id' => $order->account_id,
                'payment_id' => $payment?->id,
                'order_item_id' => $item->id,
                'method' => RefundMethod::AccountCredit,
                'status' => RefundStatus::Completed,
                'amount_cents' => $item->amount_cents,
                'currency' => 'EUR',
                'reason' => Str::limit($reason, 250),
                'processed_at' => now(),
            ]);

            $this->ledger->credit($order->account()->firstOrFail(), $item->amount_cents, LedgerEntryType::Refund, "Refund: {$item->domain_name} could not be delivered", [
                'order_id' => $order->id,
                'refund_id' => $refund->id,
            ]);

            Audit::record('order_item.refunded_to_credit', null, [
                'order_item_id' => $item->id,
                'order' => $order->uuid,
                'refund' => $refund->uuid,
                'amount_cents' => $item->amount_cents,
                'reason' => Str::limit($reason, 200),
            ], $order->account_id);

            // An order nobody placed (an automatic renewal, P42) is told to the account's first owner.
            $user = $order->user ?? $order->account()->first()?->firstOwner();

            if ($user !== null) {
                DB::afterCommit(fn () => $user->notify(new OrderItemRefunded($item, $item->amount_cents)));
            }
        });
    }
}
