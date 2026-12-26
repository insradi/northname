<?php

namespace App\Billing;

use App\Billing\Contracts\IssuesInvoices;
use App\Enums\LedgerEntryType;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Models\Account;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\CreditWithdrawn;
use App\Notifications\PaymentRefunded;
use App\Notifications\RefundedToCredit;
use App\Payments\Bank\Iban;
use App\Payments\OriginalMethodRefunds;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The refunds staff make by hand (P36), next to the automatic ones a gateway can do itself (P32 PayPal, P33 BTCPay):
 *
 * - **Back to account credit**, whatever the customer paid with. Immediate: the credit is there at once.
 * - **By bank transfer**, for money that arrived by bank transfer. It waits as `pending` until staff confirm they
 *   made the transfer, because only a person can do that.
 * - **Paying out account credit** the customer asks for. The balance leaves the ledger straight away, so it can't be
 *   spent while the transfer is being made; cancelling puts it back.
 *
 * **Domains are not refundable**: a registered name has already been paid for at the registry.
 * These tools exist for failed registrations, overpayments, unused credit and goodwill, and nothing here is offered
 * to customers — every refund is a staff decision.
 */
class ManualRefunds
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly IssuesInvoices $invoices,
        private readonly OriginalMethodRefunds $refunds,
        private readonly BonusCredit $bonus,
    ) {}

    /**
     * What is left of a payment after everything already given back, by any means.
     */
    public function refundableCents(Payment $payment): int
    {
        return $this->refunds->refundableCents($payment);
    }

    /**
     * Whether a payment can be given back as credit. Added credit is that already.
     */
    public function canGoToCredit(Payment $payment): bool
    {
        return ! $this->refunds->isTopUp($payment);
    }

    /**
     * Whether a payment can be given back by bank transfer. Added credit, and what was paid from credit, can only leave through the
     * account (withdrawCredit): there it is taken off the balance, and a bonus (P71) stays behind.
     */
    public function canGoToBank(Payment $payment): bool
    {
        return $payment->gateway !== PaymentGateway::AccountCredit && ! $this->refunds->isTopUp($payment);
    }

    /**
     * Gives part or all of a payment back as account credit. The customer can spend it or ask for it to be paid out.
     */
    public function toCredit(Payment $payment, int $cents, string $reason, User $staff): Refund
    {
        $this->guard($payment, $cents);

        if (! $this->canGoToCredit($payment)) {
            throw new LogicException('This payment added account credit, so the customer has it as credit already.');
        }

        $refund = DB::transaction(function () use ($payment, $cents, $reason, $staff): Refund {
            Payment::query()->whereKey($payment->id)->lockForUpdate()->value('id');
            // Once more now that nobody else can: two clicks at the same moment must not refund twice (P51).
            $this->guard($payment, $cents);

            $refund = Refund::create([
                'account_id' => $payment->account_id,
                'payment_id' => $payment->id,
                'created_by' => $staff->id,
                'method' => RefundMethod::AccountCredit,
                'status' => RefundStatus::Completed,
                'amount_cents' => $cents,
                'currency' => 'EUR',
                'reason' => Str::limit($reason, 250),
                'processed_at' => now(),
            ]);

            $this->ledger->credit($payment->account()->firstOrFail(), $cents, LedgerEntryType::Refund, 'Refunded to account credit', [
                'payment_id' => $payment->id,
                'refund_id' => $refund->id,
            ]);

            $this->audit('payment.refunded_to_credit', $refund, $staff);

            return $refund;
        });

        $this->updatePaymentStatus($payment);
        $this->tellCustomer($refund);

        return $refund;
    }

    /**
     * Opens a bank transfer back to the customer. Nothing has moved yet: staff make the transfer in their bank and
     * then mark it sent.
     */
    public function byBankTransfer(Payment $payment, int $cents, string $reason, string $iban, string $name, User $staff): Refund
    {
        $this->guard($payment, $cents);

        if (! $this->canGoToBank($payment)) {
            throw new LogicException('This is account credit. Refund it to credit if need be, and pay it out from the account’s page.');
        }

        $refund = DB::transaction(function () use ($payment, $cents, $reason, $iban, $name, $staff): Refund {
            Payment::query()->whereKey($payment->id)->lockForUpdate()->value('id');
            $this->guard($payment, $cents);

            $refund = Refund::create([
                'account_id' => $payment->account_id,
                'payment_id' => $payment->id,
                'created_by' => $staff->id,
                'method' => RefundMethod::BankTransfer,
                'status' => RefundStatus::Pending,
                'amount_cents' => $cents,
                'currency' => 'EUR',
                'reason' => Str::limit($reason, 250),
                'payout_iban' => self::tidyIban($iban),
                'payout_name' => Str::limit($name, 120, ''),
            ]);

            $this->audit('refund.bank_transfer_opened', $refund, $staff);

            return $refund;
        });

        $this->updatePaymentStatus($payment);

        return $refund;
    }

    /**
     * Pays account credit out to the customer's bank, on their request. The balance leaves the ledger now, so it
     * cannot be spent while the transfer is being made.
     */
    public function withdrawCredit(Account $account, int $cents, string $reason, string $iban, string $name, User $staff): Refund
    {
        if ($cents <= 0) {
            throw new LogicException('A withdrawal must be more than zero.');
        }

        $bonus = $this->bonus->left($account);

        if ($bonus > 0 && $cents > $this->bonus->payable($account)) {
            throw new LogicException(sprintf('%s of the credit was given for invitations, which is never paid out. At most %s can be.', LocaleFormat::money($bonus, 'EUR', 'en'), LocaleFormat::money($this->bonus->payable($account), 'EUR', 'en')));
        }

        $refund = DB::transaction(function () use ($account, $cents, $reason, $iban, $name, $staff): Refund {
            $refund = Refund::create([
                'account_id' => $account->id,
                'created_by' => $staff->id,
                'method' => RefundMethod::CreditWithdrawal,
                'status' => RefundStatus::Pending,
                'amount_cents' => $cents,
                'currency' => 'EUR',
                'reason' => Str::limit($reason, 250),
                'payout_iban' => self::tidyIban($iban),
                'payout_name' => Str::limit($name, 120, ''),
            ]);

            // Throws InsufficientCredit rather than let the balance go below zero.
            $this->ledger->debit($account, $cents, LedgerEntryType::Withdrawal, 'Credit paid out on request', [
                'refund_id' => $refund->id,
            ]);

            $this->audit('credit.withdrawal_opened', $refund, $staff);

            return $refund;
        });

        return $refund;
    }

    /**
     * Staff made the transfer. The refund completes, its credit note is written if money left a sale, and the
     * customer is told.
     */
    public function markSent(Refund $refund, User $staff, ?string $bankReference = null): void
    {
        if (! $refund->method->isManual() || $refund->status !== RefundStatus::Pending) {
            throw new LogicException('Only a manual refund that is still waiting can be marked as sent.');
        }

        DB::transaction(function () use ($refund, $staff, $bankReference): void {
            $refund->update([
                'status' => RefundStatus::Completed,
                'processed_at' => now(),
                'gateway_reference' => $bankReference === null ? null : Str::limit($bankReference, 128, ''),
            ]);

            $this->invoices->creditNoteFor($refund);
            $this->audit('refund.sent', $refund, $staff);
        });

        $payment = $refund->payment()->first();

        if ($payment !== null) {
            $this->updatePaymentStatus($payment);
        }

        $this->tellCustomer($refund->refresh());
    }

    /**
     * The transfer was never made. A withdrawal puts the credit back; a refund of a payment simply becomes
     * refundable again.
     */
    public function cancel(Refund $refund, User $staff, string $reason): void
    {
        if (! $refund->method->isManual() || $refund->status !== RefundStatus::Pending) {
            throw new LogicException('Only a manual refund that is still waiting can be cancelled.');
        }

        DB::transaction(function () use ($refund, $staff, $reason): void {
            $refund->update([
                'status' => RefundStatus::Failed,
                'reason' => Str::limit(trim($refund->reason.' — cancelled: '.$reason), 250),
            ]);

            if ($refund->method === RefundMethod::CreditWithdrawal) {
                $this->ledger->credit($refund->account()->firstOrFail(), $refund->amount_cents, LedgerEntryType::Adjustment, 'Withdrawal cancelled', [
                    'refund_id' => $refund->id,
                ]);
            }

            $this->audit('refund.cancelled', $refund, $staff);
        });

        $payment = $refund->payment()->first();

        if ($payment !== null) {
            $this->updatePaymentStatus($payment);
        }
    }

    /**
     * The IBAN as banks print it: upper case, no spaces.
     */
    public static function tidyIban(string $iban): string
    {
        return Iban::tidy($iban);
    }

    public static function looksLikeIban(string $iban): bool
    {
        return Iban::isValid($iban);
    }

    private function guard(Payment $payment, int $cents): void
    {
        if ($payment->status === PaymentStatus::Reversed) {
            throw new LogicException('This payment was already taken back by the payer, so there is nothing to refund.');
        }

        if ($cents <= 0 || $cents > $this->refundableCents($payment)) {
            throw new LogicException('The refund must be more than zero and at most what is left of the payment.');
        }
    }

    /**
     * A refund never lowers a reversed payment's status: a chargeback is not a refund Northname made.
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

    private function tellCustomer(Refund $refund): void
    {
        $order = $refund->payment()->first()?->paymentRequest?->order;
        $user = $order === null ? null : $order->user;
        $user ??= $refund->account()->first()?->users()->wherePivot('role', 'owner')->first();

        if (! $user instanceof User) {
            return;
        }

        $notification = match ($refund->method) {
            RefundMethod::CreditWithdrawal => new CreditWithdrawn($refund),
            RefundMethod::AccountCredit => new RefundedToCredit($refund),
            default => new PaymentRefunded($refund),
        };

        DB::afterCommit(fn () => $user->notify($notification));
    }

    private function audit(string $event, Refund $refund, User $staff): void
    {
        Audit::record($event, $staff, [
            'refund' => $refund->uuid,
            'payment' => $refund->payment()->first()?->uuid,
            'method' => $refund->method->value,
            'amount_cents' => $refund->amount_cents,
            'status' => $refund->status->value,
        ], $refund->account_id);
    }
}
