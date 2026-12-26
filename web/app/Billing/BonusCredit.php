<?php

namespace App\Billing;

use App\Enums\LedgerEntryType;
use App\Models\Account;

/**
 * How much of an account's credit was given and not paid in (P71): the bonus for an invitation. It pays for orders like the rest of
 * the credit and is used up first, but nobody gets it in money, or a few invented friends would be a way to earn some.
 *
 * What went into an order as a bonus comes back as one when the order is refunded to credit.
 */
class BonusCredit
{
    /**
     * The part of the balance that is a bonus.
     */
    public function left(Account $account): int
    {
        if (! $account->ledgerEntries()->where('type', LedgerEntryType::Bonus->value)->exists()) {
            return 0;
        }

        $left = 0;
        /** @var array<int, int> $inOrders The bonus each order was paid with */
        $inOrders = [];

        foreach ($account->ledgerEntries()->with('payment.paymentRequest')->orderBy('id')->get() as $entry) {
            $order = (int) ($entry->order_id ?? $entry->payment?->paymentRequest?->order_id);

            if ($entry->type === LedgerEntryType::Bonus) {
                $left += $entry->amount_cents;
            } elseif ($entry->type === LedgerEntryType::OrderPayment) {
                $used = min($left, -$entry->amount_cents);
                $left -= $used;
                $inOrders[$order] = ($inOrders[$order] ?? 0) + $used;
            } elseif ($entry->type === LedgerEntryType::Refund) {
                $back = min($inOrders[$order] ?? 0, $entry->amount_cents);
                $left += $back;
                $inOrders[$order] = ($inOrders[$order] ?? 0) - $back;
            }
        }

        return max(0, min($left, $account->creditBalanceCents()));
    }

    /**
     * The part of the balance that can be paid out.
     */
    public function payable(Account $account): int
    {
        return $account->creditBalanceCents() - $this->left($account);
    }
}
