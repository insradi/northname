<?php

namespace App\Security;

use App\Enums\AccountRecoveryStatus;
use App\Models\AccountRecovery;
use App\Models\User;
use App\Notifications\AccountRecoveryCancelled;
use App\Notifications\AccountRecoveryStarted;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification as StaffNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Removing a customer's two-factor authentication when they have lost it (P49), the way docs/runbooks/
 * account-recovery.md describes: staff check who they are against the holder details and the order history, open a
 * recovery, and every email on the customer's accounts is told, with a link to stop it. Only after the waiting period
 * (72 hours) can staff complete it. Every step is audited; nothing here is ever done by the customer alone.
 *
 * Messages are for staff (the admin panel), so they are plain English.
 */
class AccountRecoveries
{
    /** The identity checks staff must have done, and say so, before a recovery can start. */
    public const CHECKS = [
        'holder' => 'The holder details of their domains match what they told us (name, address, phone)',
        'orders' => 'Their order history matches what they told us (an order number, its amount and how it was paid)',
    ];

    public function __construct(private readonly SecurityAlerts $alerts) {}

    public static function hours(): int
    {
        return config()->integer('northname.security.recovery_wait_hours');
    }

    /**
     * @param  list<string>  $checks  Keys of CHECKS that staff did
     *
     * @throws SecurityProblem
     */
    public function open(User $customer, User $staff, array $checks, ?string $notes): AccountRecovery
    {
        if ($customer->is_staff) {
            throw new SecurityProblem('This is a staff user. This recovery is only for customers.');
        }

        if (! $customer->hasEnabledTwoFactorAuthentication()) {
            throw new SecurityProblem('This customer has no two-factor authentication to remove. A forgotten password is reset from the sign-in page.');
        }

        if (array_diff(array_keys(self::CHECKS), $checks) !== []) {
            throw new SecurityProblem('Do both identity checks before starting a recovery.');
        }

        if ($this->waitingFor($customer) !== null) {
            throw new SecurityProblem('A recovery for this customer is already waiting.');
        }

        $recovery = AccountRecovery::create([
            'user_id' => $customer->id,
            'opened_by' => $staff->id,
            'identity_checks' => array_values(array_intersect(array_keys(self::CHECKS), $checks)),
            'notes' => $notes === null || trim($notes) === '' ? null : Str::limit(trim($notes), 2000),
            'status' => AccountRecoveryStatus::Waiting,
            'completes_at' => now()->addHours(self::hours()),
        ]);

        Audit::record('security.recovery_opened', $staff, ['recovery' => $recovery->uuid, 'customer' => $customer->id]);

        Notification::send($this->everyone($customer), new AccountRecoveryStarted($recovery));

        return $recovery;
    }

    /**
     * By staff in the admin panel, or from the link in the notice by the customer or anyone in their accounts.
     *
     * @throws SecurityProblem
     */
    public function cancel(AccountRecovery $recovery, User $by, string $reason): void
    {
        $customer = $recovery->user()->firstOrFail();

        if (! $by->is_staff && ! $this->everyone($customer)->contains('id', $by->id)) {
            throw new SecurityProblem('Only staff, the customer or someone in their accounts can cancel this.');
        }

        DB::transaction(function () use ($recovery, $by, $reason): void {
            $locked = AccountRecovery::query()->lockForUpdate()->findOrFail($recovery->id);

            if ($locked->status !== AccountRecoveryStatus::Waiting) {
                throw new SecurityProblem('This recovery is no longer waiting.');
            }

            $locked->update([
                'status' => AccountRecoveryStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $by->id,
                'cancel_reason' => Str::limit($reason, 250),
            ]);
        });

        Audit::record('security.recovery_cancelled', $by, ['recovery' => $recovery->uuid, 'customer' => $customer->id]);

        $customer->notify(new AccountRecoveryCancelled($recovery->refresh()));

        // Stopped from the email: maybe the customer changed their mind, maybe someone else was trying it on.
        if (! $by->is_staff) {
            $staff = User::query()->where('is_staff', true)->get();

            if ($staff->isNotEmpty()) {
                StaffNotification::make()
                    ->warning()
                    ->title('A two-factor recovery was cancelled from its email')
                    ->body(sprintf('%s cancelled the recovery for %s. Talk to the customer before starting another one.', $by->email, $customer->email))
                    ->sendToDatabase($staff);
            }
        }
    }

    /**
     * Only once the waiting period is over. The second factor and the recovery codes are removed, and everyone who
     * looks after the customer's accounts is alerted.
     *
     * @throws SecurityProblem
     */
    public function complete(AccountRecovery $recovery, User $staff): void
    {
        $customer = DB::transaction(function () use ($recovery, $staff): User {
            $locked = AccountRecovery::query()->lockForUpdate()->findOrFail($recovery->id);

            if ($locked->status !== AccountRecoveryStatus::Waiting) {
                throw new SecurityProblem('This recovery is no longer waiting.');
            }

            $completesAt = $locked->getAttribute('completes_at');

            if ($completesAt instanceof CarbonInterface && $completesAt->isFuture()) {
                throw new SecurityProblem('The waiting period ends '.LocaleFormat::dateTime($completesAt, 'en').' UTC. Complete the recovery after that.');
            }

            $customer = $locked->user()->firstOrFail();
            $customer->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            $locked->update(['status' => AccountRecoveryStatus::Completed, 'completed_at' => now(), 'completed_by' => $staff->id]);

            return $customer;
        });

        Audit::record('security.recovery_completed', $staff, ['recovery' => $recovery->uuid, 'customer' => $customer->id]);
        Audit::record('two_factor.removed_by_staff', $customer, ['recovery' => $recovery->uuid]);

        $this->alerts->twoFactorDisabled($customer, byStaff: true);
    }

    public function waitingFor(User $customer): ?AccountRecovery
    {
        return AccountRecovery::query()
            ->where('user_id', $customer->id)
            ->where('status', AccountRecoveryStatus::Waiting->value)
            ->first();
    }

    /**
     * The customer and every member of every account they are in: the notice goes to all of them.
     *
     * @return Collection<int, User>
     */
    public function everyone(User $customer): Collection
    {
        $people = new Collection([$customer]);

        foreach ($customer->accounts()->get() as $account) {
            $people = $people->merge($account->users()->get());
        }

        return $people->unique('id')->values();
    }
}
