<?php

namespace App\Payments;

use App\Billing\Contracts\IssuesInvoices;
use App\Billing\InsufficientCredit;
use App\Billing\Ledger;
use App\Checkout\OrderReview;
use App\Enums\LedgerEntryType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Notifications\PaymentCredited;
use App\Notifications\PaymentPartlyReceived;
use App\Notifications\PaymentReceived;
use App\Orders\OrderFulfilment;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Money arriving for a payment request, from any gateway (P31).
 *
 * - The request is paid once completed payments cover its amount: the order is marked paid, its invoice issued and
 *   its registration started. Anything paid beyond the amount goes to account credit.
 * - Less than the amount keeps the request open, and the customer is told what is still due.
 * - Money for a request that is no longer open (the order expired or was already paid) goes to account credit.
 *
 * Recording is idempotent per gateway reference, so the same bank line or webhook recorded twice counts once.
 */
class PaymentSettlement
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly OrderFulfilment $fulfilment,
        private readonly IssuesInvoices $invoices,
        private readonly OrderReview $review,
    ) {}

    public function paidCents(PaymentRequest $request): int
    {
        return (int) $request->payments()->where('status', PaymentStatus::Completed->value)->sum('amount_cents');
    }

    public function remainingCents(PaymentRequest $request): int
    {
        return max(0, $request->amount_cents - $this->paidCents($request));
    }

    /**
     * @param  array<string, mixed>  $raw  The gateway's payload, stored encrypted; never shown in admin
     */
    public function receive(
        PaymentRequest $request,
        int $amountCents,
        string $gatewayReference,
        ?CarbonInterface $receivedAt = null,
        array $raw = [],
        ?User $staff = null,
    ): Settlement {
        if ($amountCents <= 0) {
            throw new LogicException('A received payment must be a positive amount.');
        }

        return DB::transaction(function () use ($request, $amountCents, $gatewayReference, $receivedAt, $raw, $staff): Settlement {
            $request = PaymentRequest::query()->with('order')->lockForUpdate()->findOrFail($request->id);

            $existing = Payment::query()
                ->where('gateway', $request->gateway->value)
                ->where('gateway_reference', $gatewayReference)
                ->first();

            if ($existing !== null) {
                return new Settlement($existing, Settlement::DUPLICATE);
            }

            $payment = Payment::create([
                'account_id' => $request->account_id,
                'payment_request_id' => $request->id,
                'gateway' => $request->gateway,
                'gateway_reference' => $gatewayReference,
                'status' => PaymentStatus::Completed,
                'amount_cents' => $amountCents,
                'currency' => 'EUR',
                'raw' => $raw === [] ? null : $raw,
                'received_at' => $receivedAt ?? now(),
            ]);

            $order = $request->order;
            $open = $request->status === PaymentRequestStatus::Open
                && ($order === null || $order->status === OrderStatus::PendingPayment);

            if (! $open) {
                $this->toCredit($payment, $amountCents, 'Payment received after its order closed', $order);
                $settlement = new Settlement($payment, Settlement::CREDITED, $amountCents);
            } else {
                $paid = $this->paidCents($request);

                if ($paid < $request->amount_cents) {
                    $settlement = new Settlement($payment, Settlement::PARTIAL, 0, $request->amount_cents - $paid);
                } else {
                    $excess = $paid - $request->amount_cents;
                    $request->update(['status' => PaymentRequestStatus::Paid, 'paid_at' => now()]);

                    if ($excess > 0) {
                        $this->toCredit($payment, $excess, 'Paid more than the amount due', $order);
                    }

                    if ($order !== null) {
                        $this->orderPaid($order, $payment);
                    }

                    $settlement = new Settlement($payment, Settlement::PAID, $excess);
                }
            }

            Audit::record('payment.received', $staff, [
                'payment' => $payment->uuid,
                'payment_request' => $request->uuid,
                'gateway' => $request->gateway->value,
                'amount_cents' => $amountCents,
                'outcome' => $settlement->outcome,
                'credited_cents' => $settlement->creditedCents,
            ], $request->account_id);

            $this->notify($request, $order, $settlement);

            return $settlement;
        });
    }

    /**
     * Pays an open account-credit request in full from the balance.
     *
     * @throws InsufficientCredit
     */
    public function payFromCredit(PaymentRequest $request, ?User $user = null): Payment
    {
        return DB::transaction(function () use ($request, $user): Payment {
            $request = PaymentRequest::query()->with(['order', 'account'])->lockForUpdate()->findOrFail($request->id);

            if ($request->gateway !== PaymentGateway::AccountCredit || $request->status !== PaymentRequestStatus::Open) {
                throw new LogicException("Payment request {$request->uuid} is not an open account credit request.");
            }

            $payment = Payment::create([
                'account_id' => $request->account_id,
                'payment_request_id' => $request->id,
                'gateway' => PaymentGateway::AccountCredit,
                'gateway_reference' => 'credit:'.$request->uuid,
                'status' => PaymentStatus::Completed,
                'amount_cents' => $request->amount_cents,
                'currency' => 'EUR',
                'received_at' => now(),
            ]);

            $this->ledger->debit($request->account, $request->amount_cents, LedgerEntryType::OrderPayment, 'Order paid from account credit', [
                'payment_id' => $payment->id,
                'order_id' => $request->order_id,
            ]);

            $request->update(['status' => PaymentRequestStatus::Paid, 'paid_at' => now()]);

            Audit::record('payment.received', $user, [
                'payment' => $payment->uuid,
                'payment_request' => $request->uuid,
                'gateway' => PaymentGateway::AccountCredit->value,
                'amount_cents' => $request->amount_cents,
                'outcome' => Settlement::PAID,
            ], $request->account_id);

            if ($request->order !== null) {
                $this->orderPaid($request->order, $payment);
            }

            return $payment;
        });
    }

    /**
     * An order that costs nothing (P66: a registry may take nothing for a transfer, and the shop neither). There is nothing
     * to pay and nothing to invoice, so it goes ahead at once.
     */
    public function nothingToPay(Order $order): void
    {
        if ($order->total_cents !== 0 || $order->status !== OrderStatus::PendingPayment) {
            throw new LogicException("Order {$order->uuid} has something to pay.");
        }

        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $this->carryOut($order);
    }

    private function orderPaid(Order $order, Payment $payment): void
    {
        if ($order->status !== OrderStatus::PendingPayment) {
            return;
        }

        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $this->invoices->issueFor($order, $payment);
        $this->carryOut($order);
    }

    private function carryOut(Order $order): void
    {
        // An order fraud screening flagged is paid and invoiced like any other, but **nothing is registered** until
        // a person has approved it (P47). Money is never taken hostage: rejecting refunds it.
        if ($order->refresh()->awaitsReview()) {
            $this->review->hold($order);

            return;
        }

        $this->fulfilment->start($order);
    }

    private function toCredit(Payment $payment, int $cents, string $description, ?Order $order): void
    {
        $account = $payment->account()->firstOrFail();

        $this->ledger->credit($account, $cents, LedgerEntryType::TopUp, $description, [
            'payment_id' => $payment->id,
            'order_id' => $order?->id,
        ]);
    }

    private function notify(PaymentRequest $request, ?Order $order, Settlement $settlement): void
    {
        $user = $order === null ? null : $order->user;
        $user ??= $request->account()->first()?->users()->wherePivot('role', 'owner')->first();

        if (! $user instanceof User) {
            return;
        }

        DB::afterCommit(function () use ($user, $request, $order, $settlement): void {
            if ($settlement->outcome === Settlement::PAID && $order !== null) {
                $user->notify(new PaymentReceived($order, $settlement->creditedCents));
            } elseif ($settlement->outcome === Settlement::PARTIAL) {
                $user->notify(new PaymentPartlyReceived($request, $settlement->payment->amount_cents, $settlement->remainingCents));
            } elseif ($settlement->outcome === Settlement::CREDITED) {
                $user->notify(new PaymentCredited($settlement->payment, $settlement->creditedCents));
            }
        });
    }
}
