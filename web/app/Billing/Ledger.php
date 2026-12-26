<?php

namespace App\Billing;

use App\Enums\LedgerEntryType;
use App\Models\Account;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Account credit (P31). Every change is a new ledger entry carrying the running balance; the account row is locked
 * while an entry is written, so two payments at the same moment can't both spend the same credit.
 */
class Ledger
{
    public function balance(Account $account): int
    {
        return $account->creditBalanceCents();
    }

    /**
     * Adds credit: a top-up, an overpayment, a late payment or a refund.
     *
     * @param  array{payment_id?: int|null, order_id?: int|null, refund_id?: int|null}  $links
     */
    public function credit(Account $account, int $amountCents, LedgerEntryType $type, string $description, array $links = []): LedgerEntry
    {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Credit must be a positive amount.');
        }

        return $this->write($account, $amountCents, $type, $description, $links);
    }

    /**
     * Spends credit.
     *
     * @param  array{payment_id?: int|null, order_id?: int|null, refund_id?: int|null}  $links
     *
     * @throws InsufficientCredit
     */
    public function debit(Account $account, int $amountCents, LedgerEntryType $type, string $description, array $links = []): LedgerEntry
    {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('A debit must be a positive amount.');
        }

        return $this->write($account, -$amountCents, $type, $description, $links);
    }

    /**
     * @param  array{payment_id?: int|null, order_id?: int|null, refund_id?: int|null}  $links
     */
    private function write(Account $account, int $amountCents, LedgerEntryType $type, string $description, array $links): LedgerEntry
    {
        return DB::transaction(function () use ($account, $amountCents, $type, $description, $links): LedgerEntry {
            Account::query()->whereKey($account->id)->lockForUpdate()->value('id');

            // Read with a lock as well, so it is the balance of this moment, whatever this transaction has read before (P51).
            $now = (int) ($account->ledgerEntries()->latest('id')->lockForUpdate()->value('balance_after_cents') ?? 0);
            $balance = $now + $amountCents;

            if ($balance < 0) {
                throw new InsufficientCredit($now, -$amountCents);
            }

            return $account->ledgerEntries()->create([
                'type' => $type,
                'amount_cents' => $amountCents,
                'balance_after_cents' => $balance,
                'currency' => 'EUR',
                'payment_id' => $links['payment_id'] ?? null,
                'order_id' => $links['order_id'] ?? null,
                'refund_id' => $links['refund_id'] ?? null,
                'description' => mb_substr($description, 0, 255),
            ]);
        });
    }
}
