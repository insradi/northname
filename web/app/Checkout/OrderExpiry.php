<?php

namespace App\Checkout;

use App\Billing\Ledger;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentRequestStatus;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Notifications\OrderExpired;
use App\Payments\PaymentSettlement;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Unpaid orders past their payment deadline are cancelled (`orders:expire`, every 15 minutes): the order and its
 * open payment requests expire, the items are cancelled, anything already paid towards it goes to account credit,
 * and the customer is told. An unpaid order its customer withdraws from ends the same way (App\Checkout\Withdrawals).
 */
class OrderExpiry
{
    public function __construct(
        private readonly PaymentSettlement $settlement,
        private readonly Ledger $ledger,
    ) {}

    public function run(): int
    {
        $expired = 0;

        $ids = Order::query()
            ->where('status', OrderStatus::PendingPayment->value)
            ->where('expires_at', '<=', now())
            ->pluck('id');

        foreach ($ids as $id) {
            $result = $this->close((int) $id, OrderStatus::Expired, PaymentRequestStatus::Expired, 'order.expired');

            if ($result !== null) {
                [$order, $credited] = $result;
                $order->user?->notify(new OrderExpired($order, $credited));
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Cancels an order nobody has paid yet, because its customer withdrew from it. False when it isn't waiting for
     * payment, or part of it has arrived: that money is sent back by a person.
     */
    public function cancel(Order $order): bool
    {
        foreach ($order->paymentRequests()->get() as $request) {
            if ($this->settlement->paidCents($request) > 0) {
                return false;
            }
        }

        return $this->close($order->id, OrderStatus::Cancelled, PaymentRequestStatus::Cancelled, 'order.withdrawn') !== null;
    }

    /**
     * @return array{Order, int}|null The order and what went to account credit; null when it isn't waiting for payment
     */
    private function close(int $id, OrderStatus $status, PaymentRequestStatus $requestStatus, string $event): ?array
    {
        return DB::transaction(function () use ($id, $status, $requestStatus, $event): ?array {
            $order = Order::query()->lockForUpdate()->find($id);

            // A payment may have arrived in the meantime.
            if ($order === null || $order->status !== OrderStatus::PendingPayment) {
                return null;
            }

            $order->update(['status' => $status]);
            $order->items()->where('status', OrderItemStatus::Pending->value)->update(['status' => OrderItemStatus::Cancelled->value, 'transfer_code' => null]);
            $credited = 0;

            foreach ($order->paymentRequests()->where('status', PaymentRequestStatus::Open->value)->get() as $request) {
                $request->update(['status' => $requestStatus]);
                $credited += $this->creditPartPayments($order, $request);
            }

            Audit::record($event, null, ['order' => $order->uuid, 'credited_cents' => $credited], $order->account_id);

            return [$order, $credited];
        });
    }

    /**
     * Part of the amount may have arrived before the deadline (a bank transfer short of the total). It is not lost:
     * it goes to account credit.
     */
    private function creditPartPayments(Order $order, PaymentRequest $request): int
    {
        $paid = $this->settlement->paidCents($request);

        if ($paid > 0) {
            $paymentId = $request->payments()->latest('id')->value('id');

            $this->ledger->credit($order->account()->firstOrFail(), $paid, LedgerEntryType::TopUp, 'Part payment of an order that expired unpaid', [
                'payment_id' => is_numeric($paymentId) ? (int) $paymentId : null,
                'order_id' => $order->id,
            ]);
        }

        return $paid;
    }
}
