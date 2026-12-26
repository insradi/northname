<?php

namespace App\ClientArea;

use App\Enums\AccountRole;
use App\Enums\DomainStatus;
use App\Enums\OrderStatus;
use App\Enums\SupportTicketStatus;
use App\Models\Account;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * What every client-area page shows around its content (P40): the account being worked in, the others to switch to,
 * the member's role, and the counts on the navigation's badges (support answers since P58).
 */
final readonly class AccountShell
{
    /**
     * @param  Collection<int, Account>  $accounts
     */
    public function __construct(
        public User $user,
        public Account $account,
        public ?AccountRole $role,
        public Collection $accounts,
        public int $domainsNeedingAttention,
        public int $ordersWaiting,
        public int $supportAnswered = 0,
    ) {}

    public static function for(User $user): ?self
    {
        $account = app(CurrentAccount::class)->for($user);

        if ($account === null) {
            return null;
        }

        return new self(
            $user,
            $account,
            $user->roleIn($account),
            $user->accounts()->orderBy('name')->get(),
            // Expiring within the warning window, expired or in redemption: domains that need the customer.
            $account->domains()
                ->where(fn ($query) => $query
                    ->where(fn ($soon) => $soon
                        ->where('status', DomainStatus::Active->value)
                        ->where('expires_at', '<=', now()->addDays(config()->integer('northname.client_area.expiring_days'))))
                    ->orWhereIn('status', [DomainStatus::Expired->value, DomainStatus::Redemption->value]))
                ->count(),
            $account->orders()->where('status', OrderStatus::PendingPayment->value)->count(),
            // Support requests we answered, until the customer writes again or they close (P58).
            SupportTicket::query()->where('account_id', $account->id)->where('status', SupportTicketStatus::Answered->value)->count(),
        );
    }
}
