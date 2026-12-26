<?php

use App\Billing\InsufficientCredit;
use App\Billing\Ledger;
use App\Enums\LedgerEntryType;
use App\Models\Account;
use Illuminate\Support\Facades\DB;

/*
 * Two orders at the same moment could both spend the same credit (P51): the second waited for the first one's lock, and then went on
 * with the balance it had read before. Two processes against a real database showed it, and show now that only one pays. What makes
 * the difference is held here.
 */

it('asks the database for what others have saved by now, not for what it read before', function () {
    expect(DB::scalar('select @@transaction_isolation'))->toBe('READ-COMMITTED');
});

it('reads the balance under the lock', function () {
    $account = Account::factory()->create();
    app(Ledger::class)->credit($account, 1000, LedgerEntryType::TopUp, 'Added');

    DB::enableQueryLog();
    app(Ledger::class)->debit($account, 400, LedgerEntryType::OrderPayment, 'Spent');
    $asked = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $balance = array_values(array_filter($asked, fn (string $query): bool => str_contains($query, 'balance_after_cents') && str_starts_with($query, 'select')));

    expect($asked[0])->toContain('`accounts`')->toContain('for update')
        ->and($balance)->toHaveCount(1)
        ->and($balance[0])->toContain('for update')
        ->and($account->creditBalanceCents())->toBe(600)
        ->and(fn () => app(Ledger::class)->debit($account, 601, LedgerEntryType::OrderPayment, 'Too much'))->toThrow(InsufficientCredit::class);
});
