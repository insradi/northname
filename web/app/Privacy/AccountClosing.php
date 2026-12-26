<?php

namespace App\Privacy;

use App\Api\Tokens\ApiTokens;
use App\Billing\BonusCredit;
use App\Billing\Ledger;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\IdentityCheck;
use App\Enums\AccountRole;
use App\Enums\LedgerEntryType;
use App\Enums\RefundStatus;
use App\Models\Account;
use App\Models\Cart;
use App\Models\DnsZone;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\AccountClosed;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use BackedEnum;
use Illuminate\Support\Facades\DB;

/**
 * A customer closes their Northname account (P57). They leave every account they share with another owner; an
 * account only they are in closes with them. Nothing that is still running may be left behind, so closing waits for
 * domains still with us, unfinished orders, credit that can be paid out, refunds on their way, a freeze and zones on Northname
 * DNS. A bonus (P71) is given up with the account.
 *
 * Closing stops sign-in at once; the retention run anonymises the customer and their closed accounts a set time later
 * (Rules\ClosedAccounts). Invoices and payments stay as the bookkeeping rules require.
 */
class AccountClosing
{
    public function __construct(
        private readonly IdentityCheck $identity,
        private readonly BonusCredit $bonus,
        private readonly Ledger $ledger,
    ) {}

    /**
     * Bonus credit (P71) in the accounts that close with the customer: nobody gets it in money, so it goes with them.
     */
    public function bonusLost(User $user): int
    {
        return $user->accounts()->orderBy('accounts.id')->get()
            ->filter(fn (Account $account): bool => $this->closesWith($account, $user))
            ->sum(fn (Account $account): int => $this->bonus->left($account));
    }

    /**
     * What has to be done first, one sentence each. Empty when the customer may close their account now.
     *
     * @return list<string>
     */
    public function blockers(User $user): array
    {
        $blockers = [];

        foreach ($user->accounts()->orderBy('accounts.id')->get() as $account) {
            if (! $this->closesWith($account, $user)) {
                continue;
            }

            if ($account->users()->count() > 1) {
                $blockers[] = __('You are the only owner of :account, and others work in it. Make one of them an owner, or remove them, first.', ['account' => $account->name]);

                continue;
            }

            $blockers = [...$blockers, ...$this->accountBlockers($account)];
        }

        return $blockers;
    }

    /**
     * @throws ClientAreaProblem
     */
    public function close(User $user, string $password, ?string $code): void
    {
        $this->identity->verify($user, $password, $code);

        $blockers = $this->blockers($user);

        if ($blockers !== []) {
            throw new ClientAreaProblem($blockers[0]);
        }

        DB::transaction(function () use ($user): void {
            foreach ($user->accounts()->orderBy('accounts.id')->get() as $account) {
                if ($this->closesWith($account, $user)) {
                    $bonus = $this->bonus->left($account);

                    if ($bonus > 0) {
                        $this->ledger->debit($account, $bonus, LedgerEntryType::Bonus, 'Bonus given up when the account was closed');
                    }

                    $account->update(['closed_at' => now()]);
                    Cart::query()->where('account_id', $account->id)->delete();
                    $account->nameWatches()->delete();
                    $account->webhooks()->delete();
                    Audit::record('account.closed', $user, [], $account->id);
                } else {
                    $account->users()->detach($user->id);
                    Audit::record('account.member_left', $user, ['member' => $user->id, 'closing' => true], $account->id);
                }
            }

            ApiTokens::forget($user->id);
            $user->forceFill(['closed_at' => now(), 'remember_token' => null])->save();
            Audit::record('user.closed', $user);
        });

        $user->notify(new AccountClosed(config()->integer('northname.retention.closed_account_days')));
    }

    /**
     * An account closes with the customer when they are its only owner; they simply leave any other.
     */
    private function closesWith(Account $account, User $user): bool
    {
        return $user->roleIn($account) === AccountRole::Owner
            && $account->users()->wherePivot('role', AccountRole::Owner->value)->count() === 1;
    }

    /**
     * @return list<string>
     */
    private function accountBlockers(Account $account): array
    {
        $name = ['account' => $account->name];
        $blockers = [];

        $live = $account->domains()->whereIn('status', self::values(HolderUse::LIVE))->count();

        if ($live > 0) {
            $blockers[] = trans_choice(':account still has :count domain with us. Move it to somebody else’s account here or to another registrar, or let it expire, first.|:account still has :count domains with us. Move them to somebody else’s account here or to another registrar, or let them expire, first.', $live, $name);
        }

        if ($account->orders()->whereIn('status', self::values(HolderUse::OPEN_ORDERS))->exists()) {
            $blockers[] = __(':account has an order that isn’t finished yet. Wait until it is done, or until an unpaid one expires.', $name);
        }

        $credit = $this->bonus->payable($account);

        if ($credit > 0) {
            $blockers[] = __(':account has :amount of account credit. Use it, or ask us to pay it out, first.', [...$name, 'amount' => LocaleFormat::money($credit)]);
        }

        if (Refund::query()->where('account_id', $account->id)->where('status', RefundStatus::Pending->value)->exists()) {
            $blockers[] = __('A refund to :account is still on its way. Wait until it arrives.', $name);
        }

        if ($account->isFrozen()) {
            $blockers[] = __(':account is frozen. Contact us to sort that out first.', $name);
        }

        if (DnsZone::query()->where('account_id', $account->id)->exists()) {
            $blockers[] = __(':account still has zones on :brand DNS. Delete them first, on each domain’s DNS page.', $name);
        }

        return $blockers;
    }

    /**
     * @param  list<BackedEnum>  $cases
     * @return list<string>
     */
    private static function values(array $cases): array
    {
        return array_map(fn (BackedEnum $case): string => (string) $case->value, $cases);
    }
}
