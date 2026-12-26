<?php

namespace App\Privacy\Rules;

use App\Models\Account;
use App\Models\User;
use App\Privacy\Anonymiser;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * A customer who closed their account (App\Privacy\AccountClosing) is anonymised a set time later, with every
 * account that closed with them. What the law keeps (invoices, payments) stays, under its own rule.
 */
final class ClosedAccounts implements RetentionRule
{
    public function __construct(private readonly Anonymiser $anonymiser) {}

    public function key(): string
    {
        return 'closed_accounts';
    }

    public function data(): string
    {
        return __('Your name, email address and sign-in details, and your account’s holders and billing details, once you close your account');
    }

    public function period(): string
    {
        return __('Removed :period after you close it', ['period' => Period::days($this->days())]);
    }

    public function reason(): string
    {
        return __('You asked us to delete them. The time lets anything still on its way finish, well inside the month the GDPR allows.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subDays($this->days());
        $changed = 0;

        foreach (User::query()->whereNotNull('closed_at')->whereNull('anonymised_at')->where('closed_at', '<=', $before)->get() as $user) {
            $this->anonymiser->user($user);
            $changed++;
        }

        foreach (Account::query()->whereNotNull('closed_at')->whereNull('anonymised_at')->where('closed_at', '<=', $before)->get() as $account) {
            $this->anonymiser->account($account);
            $changed++;
        }

        return $changed;
    }

    private function days(): int
    {
        return config()->integer('northname.retention.closed_account_days');
    }
}
