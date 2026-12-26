<?php

namespace App\Payments;

use App\Billing\BonusCredit;
use App\Billing\Contracts\IssuesInvoices;
use App\Billing\InsufficientCredit;
use App\Billing\Ledger;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemType;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\PaymentRefunded;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The gateway-independent half of paying money back to the customer's own payment method (P32 PayPal, P33 BTCPay):
 * how much is left to refund, the refund record, payment status, credit note, email, and taking back a refunded credit
 * top-up. Each gateway's own class talks to its API and then calls record().
 */
class OriginalMethodRefunds
{
    public function __construct(
        private readonly IssuesInvoices $invoices,
        private readonly Ledger $ledger,
        private readonly BonusCredit $bonus,
    ) {}

    /**
     * What is left of a payment, counting **every** way it has already been given back (P36): to the payment method,
     * to account credit, or by bank transfer. A failed registration refunded to credit is money the customer already
     * has, so it can't be sent a second time.
     */
    public function refundableCents(Payment $payment): int
    {
        $refunded = (int) $payment->refunds()
            ->whereIn('status', [RefundStatus::Completed->value, RefundStatus::Pending->value])
            ->sum('amount_cents');

        return max(0, $payment->amount_cents - $refunded);
    }

    /**
     * Refuses a refund that is too large, or that would pay back credit the customer has already spent. What is left as a bonus
     * (P71) doesn't stand in for it.
     */
    /**
     * One refund of a payment at a time (P51): the payment service hears of it before we write it down, so a second click in the
     * meantime would ask for another one.
     *
     * @param  Closure(): Refund  $do
     */
    public function oneAtATime(Payment $payment, Closure $do): Refund
    {
        $turn = Cache::lock("refund:{$payment->id}", 120);

        if (! $turn->get()) {
            throw new LogicException('Another refund of this payment is being made right now. Look at it again in a minute.');
        }

        try {
            return $do();
        } finally {
            $turn->release();
        }
    }

    public function guard(Payment $payment, int $cents): void
    {
        if ($cents <= 0 || $cents > $this->refundableCents($payment)) {
            throw new LogicException('The refund must be more than zero and at most what is left of the payment.');
        }

        if ($this->isTopUp($payment) && $this->bonus->payable($payment->account()->firstOrFail()) < $cents) {
            throw new LogicException('The customer has already spent this credit, so it cannot be refunded.');
        }
    }

    /**
     * Records a refund to the original method, once per gateway refund ID; a later call updates its status.
     *
     * @param  string|null  $claimUrl  Where the customer collects the refund themselves (BTCPay pull payments)
     */
    public function record(Payment $payment, string $refundId, int $cents, RefundStatus $status, string $reason, ?User $staff = null, ?string $claimUrl = null): Refund
    {
        $refund = DB::transaction(function () use ($payment, $refundId, $cents, $status, $reason, $staff, $claimUrl): Refund {
            Payment::query()->whereKey($payment->id)->lockForUpdate()->value('id');

            $refund = Refund::query()
                ->where('payment_id', $payment->id)
                ->where('gateway_reference', $refundId)
                ->first();

            if ($refund !== null) {
                if ($refund->status !== RefundStatus::Completed) {
                    $refund->update(['status' => $status, 'processed_at' => $status === RefundStatus::Completed ? now() : null]);
                }

                return $refund;
            }

            $refund = Refund::create([
                'account_id' => $payment->account_id,
                'payment_id' => $payment->id,
                'created_by' => $staff?->id,
                'method' => RefundMethod::OriginalMethod,
                'status' => $status,
                'amount_cents' => $cents,
                'currency' => 'EUR',
                'reason' => Str::limit($reason, 250),
                'gateway_reference' => $refundId,
                'processed_at' => $status === RefundStatus::Completed ? now() : null,
            ]);

            Audit::record('payment.refunded', $staff, [
                'payment' => $payment->uuid,
                'refund' => $refund->uuid,
                'gateway' => $payment->gateway->value,
                'amount_cents' => $cents,
                'status' => $status->value,
            ], $payment->account_id);

            if ($status !== RefundStatus::Failed) {
                $this->invoices->creditNoteFor($refund);
                $this->takeBackTopUp($payment, $refund);

                $user = $payment->paymentRequest?->order?->user;

                if ($user !== null) {
                    DB::afterCommit(fn () => $user->notify(new PaymentRefunded($refund, $claimUrl)));
                }
            }

            return $refund;
        });

        $this->updatePaymentStatus($payment);

        return $refund;
    }

    /**
     * Whether the money became account credit, not an order.
     */
    public function isTopUp(Payment $payment): bool
    {
        $orderId = $payment->paymentRequest?->order_id;

        return $orderId !== null && OrderItem::query()
            ->where('order_id', $orderId)
            ->where('type', OrderItemType::CreditTopUp->value)
            ->exists();
    }

    /**
     * A refunded top-up leaves the account. If the customer spent the credit meanwhile (a refund made in the
     * gateway's own dashboard can't be stopped), staff are told what is missing.
     */
    private function takeBackTopUp(Payment $payment, Refund $refund): void
    {
        if (! $this->isTopUp($payment)) {
            return;
        }

        $account = $payment->account()->firstOrFail();

        try {
            $this->ledger->debit($account, $refund->amount_cents, LedgerEntryType::Withdrawal, 'Top-up refunded to '.$payment->gateway->value, [
                'payment_id' => $payment->id,
                'refund_id' => $refund->id,
            ]);
        } catch (InsufficientCredit $shortfall) {
            Audit::record('credit.refund_shortfall', null, [
                'refund' => $refund->uuid,
                'refunded_cents' => $refund->amount_cents,
                'balance_cents' => $shortfall->balanceCents,
            ], $account->id);

            $staff = User::query()->where('is_staff', true)->get();

            if ($staff->isNotEmpty()) {
                Notification::make()
                    ->danger()
                    ->title('A refunded top-up was already spent')
                    ->body(sprintf('%s was refunded for account "%s", but its credit is only %s. Settle the difference with the customer.', LocaleFormat::money($refund->amount_cents, 'EUR', 'en'), $account->name, LocaleFormat::money($shortfall->balanceCents, 'EUR', 'en')))
                    ->sendToDatabase($staff);
            }
        }
    }

    /**
     * Pending refunds count: once asked for, the money is on its way back (a BTCPay pull payment waits for the
     * customer to claim it).
     */
    private function updatePaymentStatus(Payment $payment): void
    {
        $payment->refresh();

        if ($payment->status === PaymentStatus::Reversed) {
            return;
        }

        $refunded = $payment->amount_cents - $this->refundableCents($payment);

        $payment->update(['status' => match (true) {
            $refunded <= 0 => PaymentStatus::Completed,
            $refunded >= $payment->amount_cents => PaymentStatus::Refunded,
            default => PaymentStatus::PartiallyRefunded,
        }]);
    }
}
