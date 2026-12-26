<?php

namespace App\Invitations;

use App\Billing\Ledger;
use App\Enums\InvitationStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Account;
use App\Models\Invitation;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\InvitationRewarded;
use App\Payments\OriginalMethodRefunds;
use App\Support\Audit;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Credit for an invitation (P71, `invitations:reward` every day): both accounts get it once the invited one has an order that was
 * worth enough, was carried out, and has been paid for `northname.invitations.hold_days` without the money going back.
 *
 * An order that failed or was refunded doesn't count, and the next one may. Fraud screening (P47) has its say by itself: an order it
 * holds isn't carried out until a person has approved it. Nobody is paid for inviting themselves (SamePerson); where that isn't
 * certain, or one account brings more people than usual, a person decides.
 */
class InvitationRewards
{
    public function __construct(
        private readonly SamePerson $samePerson,
        private readonly OriginalMethodRefunds $refunds,
        private readonly Ledger $ledger,
    ) {}

    /**
     * Looks at every invitation that is still open, also when none are offered any more: a promise stays one.
     *
     * @return array<string, int> Status => how many came to it
     */
    public function run(): array
    {
        $changed = [];

        Invitation::query()->where('status', InvitationStatus::Waiting->value)->with(['inviter', 'invited'])->chunkById(100, function (Collection $invitations) use (&$changed): void {
            foreach ($invitations as $invitation) {
                $status = $this->consider($invitation);

                if ($status !== null) {
                    $changed[$status->value] = ($changed[$status->value] ?? 0) + 1;
                }
            }
        });

        $toLookAt = $changed[InvitationStatus::Review->value] ?? 0;

        if ($toLookAt > 0) {
            $this->tellStaff($toLookAt);
        }

        return $changed;
    }

    /**
     * What becomes of an invitation today; null when it goes on waiting.
     */
    public function consider(Invitation $invitation): ?InvitationStatus
    {
        $inviter = $invitation->inviter()->firstOrFail();
        $invited = $invitation->invited()->firstOrFail();
        $order = $this->orderThatCounts($invitation);

        if ($order === null) {
            return $this->isOver($invitation, $invited) ? $this->settle($invitation, InvitationStatus::Ended) : null;
        }

        $doubt = $this->samePerson->sign($inviter, $invited, $order) ?? $this->tooMany($inviter);

        if ($doubt !== null) {
            return $this->settle($invitation, $doubt->sure ? InvitationStatus::Refused : InvitationStatus::Review, $order, $doubt);
        }

        return $this->give($invitation, $order) ? InvitationStatus::Paid : null;
    }

    /**
     * Gives both accounts their credit, once. One that is closed or frozen gets none.
     *
     * @param  ?User  $staff  Who decided it, where a person did
     */
    public function give(Invitation $invitation, ?Order $order = null, ?User $staff = null): bool
    {
        $given = DB::transaction(function () use ($invitation, $order, $staff): ?array {
            $locked = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $open = $staff === null ? [InvitationStatus::Waiting] : [InvitationStatus::Review, InvitationStatus::Refused];

            if (! in_array($locked->status, $open, true)) {
                return null;
            }

            $given = [];

            foreach (['inviter' => $locked->inviter()->firstOrFail(), 'invited' => $locked->invited()->firstOrFail()] as $side => $account) {
                $cents = $account->closed_at !== null || $account->isFrozen() ? 0 : (int) $locked->getAttribute("{$side}_cents");
                $locked->setAttribute("{$side}_cents", $cents);

                if ($cents > 0) {
                    // The invited account's own order may stand beside it; the other one learns nothing of whose it was.
                    $this->ledger->credit($account, $cents, LedgerEntryType::Bonus, 'Bonus for an invitation', $side === 'invited' ? ['order_id' => $order->id ?? $locked->order_id] : []);
                    Audit::record('invitation.rewarded', $staff, ['invitation' => $locked->id, 'cents' => $cents, 'side' => $side], $account->id);
                    $given[] = [$account, new InvitationRewarded($cents, $side === 'inviter')];
                }
            }

            $locked->fill(['status' => InvitationStatus::Paid, 'settled_at' => now(), 'decided_by' => $staff?->id, 'order_id' => $order->id ?? $locked->order_id])->save();

            return $given;
        });

        foreach ($given ?? [] as [$account, $news]) {
            $account->firstOwner()?->notify($news);
        }

        $invitation->refresh();

        return $given !== null;
    }

    /**
     * A person decides that it doesn't count.
     */
    public function refuse(Invitation $invitation, User $staff, string $why): void
    {
        $this->settle($invitation, InvitationStatus::Refused, null, new Doubt('staff', $why, true), $staff);
    }

    /**
     * The first order of the invited account that was carried out, kept long enough, and worth enough after everything that
     * went back.
     */
    private function orderThatCounts(Invitation $invitation): ?Order
    {
        return Order::query()
            ->where('account_id', $invitation->invited_account_id)
            ->whereIn('status', [OrderStatus::Completed->value, OrderStatus::PartiallyFailed->value])
            ->where('paid_at', '<=', now()->subDays(config()->integer('northname.invitations.hold_days')))
            ->whereDoesntHave('items', fn ($item) => $item->where('type', OrderItemType::CreditTopUp->value))
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get()
            ->first(fn (Order $order): bool => $this->keptCents($order) >= max(1, $invitation->least_order_cents));
    }

    private function keptCents(Order $order): int
    {
        $payments = Payment::query()
            ->whereHas('paymentRequest', fn ($request) => $request->where('order_id', $order->id))
            ->whereIn('status', [PaymentStatus::Completed->value, PaymentStatus::PartiallyRefunded->value])
            ->get();

        // What was paid beyond the order is credit, not part of it.
        return min($order->total_cents, (int) $payments->sum(fn (Payment $payment): int => $this->refunds->refundableCents($payment)));
    }

    /**
     * Nothing has come of it in time, and nothing is on its way.
     */
    private function isOver(Invitation $invitation, Account $invited): bool
    {
        if ($invited->closed_at !== null) {
            return true;
        }

        return $invitation->created_at?->lessThan(now()->subMonths(config()->integer('northname.invitations.months'))) === true
            && ! $invited->orders()->where('paid_at', '>', now()->subDays(config()->integer('northname.invitations.hold_days')))->exists();
    }

    private function tooMany(Account $inviter): ?Doubt
    {
        $most = config()->integer('northname.invitations.most_a_year');
        $paid = Invitation::query()->where('inviter_account_id', $inviter->id)->where('status', InvitationStatus::Paid->value)->where('settled_at', '>=', now()->subYear())->count();

        return $paid < $most ? null : new Doubt('many', "This account has had credit for {$paid} invitations in a year.", false);
    }

    private function settle(Invitation $invitation, InvitationStatus $status, ?Order $order = null, ?Doubt $doubt = null, ?User $staff = null): InvitationStatus
    {
        $invitation->update([
            'status' => $status,
            'order_id' => $order->id ?? $invitation->getAttribute('order_id'),
            'reason' => $doubt?->reason,
            'detail' => $doubt === null ? null : Str::limit($doubt->detail, 250),
            'decided_by' => $staff?->id,
            // One that a person looks at isn't settled yet.
            'settled_at' => $status === InvitationStatus::Review ? null : now(),
        ]);

        if ($doubt !== null) {
            Audit::record($status === InvitationStatus::Review ? 'invitation.held' : 'invitation.refused', $staff, ['invitation' => $invitation->id, 'reason' => $doubt->reason], $invitation->inviter_account_id);
        }

        return $status;
    }

    private function tellStaff(int $count): void
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()
                ->warning()
                ->title($count === 1 ? 'An invitation needs a look' : "{$count} invitations need a look")
                ->body('It isn’t certain that two different people are behind them. Give the credit or refuse it under Billing → Invitations.')
                ->sendToDatabase($staff);
        }
    }
}
