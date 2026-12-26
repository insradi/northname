<?php

namespace App\Checkout;

use App\Billing\ManualRefunds;
use App\Enums\OrderItemStatus;
use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\OrderRejected;
use App\Orders\OrderFulfilment;
use App\Payments\Contracts\RefundsToOriginalMethod;
use App\Payments\Gateways;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * What happens to an order fraud screening flagged (P47).
 *
 * A held order is paid and invoiced like any other; only the registration waits. Staff then approve it, and it goes
 * through exactly as it would have, or reject it, and **the money goes straight back** — to the payment method
 * where the gateway can do it, otherwise to account credit. Nothing is ever kept from a customer whose order was
 * refused. Both decisions are audited, and only a rejection is emailed: being checked is not news the customer
 * needs, and telling them would help anybody testing what trips the screening.
 */
class OrderReview
{
    public function __construct(
        private readonly OrderFulfilment $fulfilment,
        private readonly ManualRefunds $refunds,
        private readonly Gateways $gateways,
    ) {}

    /**
     * Tells staff an order is waiting. Called once, when the payment lands.
     */
    public function hold(Order $order): void
    {
        Audit::record('order.held_for_review', null, [
            'order' => $order->uuid,
            'score' => $order->risk_score,
            'signals' => array_column($order->risk_signals ?? [], 'key'),
        ], $order->account_id);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty()) {
            return;
        }

        Notification::make()
            ->warning()
            ->title('An order is waiting to be checked')
            ->body(sprintf(
                'A paid order worth %s scored %d and is not being registered until somebody looks at it: %s',
                LocaleFormat::money($order->total_cents, 'EUR', 'en'),
                $order->risk_score,
                implode('; ', array_column($order->risk_signals ?? [], 'detail')),
            ))
            ->sendToDatabase($staff);
    }

    /**
     * The order is fine after all: it is registered exactly as it would have been.
     */
    public function approve(Order $order, User $staff, string $note = ''): void
    {
        $this->claim($order, OrderRiskStatus::Approved, $staff, $note);

        Audit::record('order.review_approved', $staff, [
            'order' => $order->uuid,
            'score' => $order->risk_score,
        ], $order->account_id);

        $this->fulfilment->start($order->refresh());
    }

    /**
     * The order is refused. Its items are cancelled and the customer gets their money back.
     *
     * @param  bool  $toOriginalMethod  Back to the card or wallet it came from, where the gateway can do it
     */
    public function reject(Order $order, User $staff, string $reason, bool $toOriginalMethod = true): void
    {
        $this->claim($order, OrderRiskStatus::Rejected, $staff, $reason);

        DB::transaction(function () use ($order): void {
            $order->items()->where('status', OrderItemStatus::Pending->value)->update(['status' => OrderItemStatus::Cancelled, 'transfer_code' => null]);
            $order->update(['status' => OrderStatus::Cancelled]);
        });

        $refunded = $this->refund($order, $staff, $reason, $toOriginalMethod);

        Audit::record('order.review_rejected', $staff, [
            'order' => $order->uuid,
            'score' => $order->risk_score,
            'reason' => Str::limit($reason, 200),
            'refunded_cents' => $refunded,
        ], $order->account_id);

        $user = $order->user()->first();

        if ($user instanceof User) {
            DB::afterCommit(fn () => $user->notify(new OrderRejected($order, $refunded)));
        }
    }

    /**
     * Money back for every completed payment on the order. A gateway that can refund itself does; anything else
     * goes to account credit, which the customer can have paid out (P36).
     */
    private function refund(Order $order, User $staff, string $reason, bool $toOriginalMethod): int
    {
        $payments = Payment::query()
            ->whereHas('paymentRequest', fn ($query) => $query->where('order_id', $order->id))
            ->whereIn('status', [PaymentStatus::Completed->value, PaymentStatus::PartiallyRefunded->value])
            ->get();

        $refunded = 0;

        foreach ($payments as $payment) {
            $left = $this->refunds->refundableCents($payment);

            if ($left <= 0) {
                continue;
            }

            $service = $toOriginalMethod ? $this->gatewayRefunds($payment) : null;

            try {
                if ($service !== null) {
                    $service->refund($payment, $left, $reason, $staff);
                } else {
                    $this->refunds->toCredit($payment, $left, $reason, $staff);
                }

                $refunded += $left;
            } catch (LogicException $failure) {
                // The money still has to go back, so a gateway that refuses is not the end of it: credit it and
                // leave staff a note rather than silently keeping a rejected customer's payment.
                Audit::record('order.review_refund_failed', $staff, [
                    'order' => $order->uuid,
                    'payment' => $payment->uuid,
                    'error' => Str::limit($failure->getMessage(), 200),
                ], $order->account_id);

                $this->refunds->toCredit($payment, $left, $reason, $staff);
                $refunded += $left;
            }
        }

        return $refunded;
    }

    private function gatewayRefunds(Payment $payment): ?RefundsToOriginalMethod
    {
        return $this->gateways->refundsFor($payment->gateway);
    }

    /**
     * Takes the order under a lock, so two people deciding at once can't both act on it.
     */
    private function claim(Order $order, OrderRiskStatus $status, User $staff, string $note): void
    {
        DB::transaction(function () use ($order, $status, $staff, $note): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if (! $locked->awaitsReview()) {
                throw new LogicException('This order is no longer waiting to be checked.');
            }

            $locked->update([
                'risk_status' => $status,
                'reviewed_by' => $staff->id,
                'reviewed_at' => now(),
                'review_note' => Str::limit($note, 250, ''),
            ]);
        });

        $order->refresh();
    }
}
