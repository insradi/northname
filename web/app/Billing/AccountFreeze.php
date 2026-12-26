<?php

namespace App\Billing;

use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\User;
use App\Registry\Pipeline\OperationQueue;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Freezing an account after a chargeback (P32). Its domains are locked at the registry, and while it is frozen
 * nothing can unlock them or hand out a transfer key (OperationQueue refuses). Staff are alerted and lift the freeze
 * in Admin → Billing → Accounts once the dispute is settled.
 */
class AccountFreeze
{
    public function __construct(private readonly OperationQueue $operations) {}

    public function freeze(Account $account, string $reason, ?User $staff = null): void
    {
        $locked = DB::transaction(function () use ($account, $reason, $staff): int {
            $account = Account::query()->lockForUpdate()->findOrFail($account->id);

            if (! $account->isFrozen()) {
                $account->update(['frozen_at' => now(), 'frozen_reason' => Str::limit($reason, 250)]);
            }

            $locked = 0;
            $frozenAt = $account->getAttribute('frozen_at');
            $since = $frozenAt instanceof CarbonInterface ? $frozenAt->getTimestamp() : 0;
            $domains = $account->domains()
                ->with('tld')
                ->whereIn('status', [DomainStatus::Active->value, DomainStatus::Expired->value])
                ->where('transfer_lock', false)
                ->get();

            foreach ($domains as $domain) {
                $this->operations->queue(
                    $domain->tld->backend,
                    RegistryOperationType::SetLock,
                    ['domain' => $domain->name, 'locked' => true],
                    $domain,
                    null,
                    'freeze:'.$account->id.':'.$domain->id.':'.$since,
                );
                $locked++;
            }

            Audit::record('account.frozen', $staff, ['reason' => Str::limit($reason, 200), 'domains_locked' => $locked], $account->id);

            return $locked;
        });

        $recipients = User::query()->where('is_staff', true)->get();

        if ($recipients->isNotEmpty()) {
            Notification::make()
                ->danger()
                ->title('An account was frozen')
                ->body($account->name.': '.Str::limit($reason, 200).sprintf(' — %d domain(s) are being locked at the registry. Lift the freeze in Billing → Accounts once settled.', $locked))
                ->sendToDatabase($recipients);
        }
    }

    public function lift(Account $account, User $staff, string $note): void
    {
        $account->update(['frozen_at' => null, 'frozen_reason' => null]);

        Audit::record('account.unfrozen', $staff, ['note' => Str::limit($note, 200)], $account->id);
    }
}
