<?php

namespace App\Renewals;

use App\Billing\InsufficientCredit;
use App\Checkout\PaymentMethods;
use App\ClientArea\DomainRenewals;
use App\ClientArea\RenewalOrders;
use App\Enums\DomainStatus;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Models\Domain;
use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Automatic renewal (P42): a domain with `auto_renew` on is renewed for a year from account credit, starting
 * `northname.renewals.lead_days` before it expires (per registry, ExpiryDates::autoRenewFrom()).
 *
 * - **Credit covers it:** an order paid from credit, placed with no user, and a notice to the owners and billing
 *   members. Once per expiry date: if that renewal fails at the registry, the customer gets the money back as credit
 *   and the reminders carry on, but it isn't tried again automatically.
 * - **Credit is short:** one notice with a link for every way to pay and for adding credit. Every run tries again, so
 *   credit added later renews the domain within the hour, up to the end of its grace period.
 * - **No renewal price for the ending:** staff are told; the reminders ask the customer to contact us.
 *
 * A domain in redemption is never restored automatically: that costs far more, and is the customer's decision.
 */
class AutoRenewals
{
    public function __construct(
        private readonly DomainRenewals $renewals,
        private readonly RenewalOrders $orders,
        private readonly PaymentMethods $methods,
        private readonly RenewalNotices $notices,
    ) {}

    /**
     * @return array{renewed: int, short: int}
     */
    public function run(): array
    {
        $result = ['renewed' => 0, 'short' => 0];
        $lead = max(array_merge([config()->integer('northname.renewals.default_lead_days')], array_map(intval(...), (array) config('northname.renewals.lead_days'))));

        Domain::query()
            ->where('auto_renew', true)
            ->whereIn('status', [DomainStatus::Active->value, DomainStatus::Expired->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays($lead))
            ->chunkById(200, function (Collection $domains) use (&$result): void {
                foreach ($domains as $domain) {
                    $outcome = $this->consider($domain);

                    if ($outcome !== null) {
                        $result[$outcome]++;
                    }
                }
            });

        return $result;
    }

    /**
     * Renews the domain now if it is due, or tells the account why it can't.
     *
     * @return 'renewed'|'short'|null
     */
    public function consider(Domain $domain): ?string
    {
        $dates = ExpiryDates::for($domain);
        $now = now();

        if ($dates === null || ! $domain->auto_renew || $now->lessThan($dates->autoRenewFrom())) {
            return null;
        }

        // Past its grace period it can only be restored, which is the customer's decision.
        $renewBy = $dates->renewBy();

        if ($domain->status === DomainStatus::Expired && $renewBy !== null && $now->greaterThanOrEqualTo($renewBy)) {
            return null;
        }

        if ($this->notices->sent($domain, NoticeKind::AUTO_RENEWED, $dates)
            || $this->renewals->waitingOrder($domain) !== null
            || $this->renewals->underway($domain)) {
            return null;
        }

        $quote = $this->renewals->options($domain)[1] ?? null;

        if ($quote === null) {
            $this->notices->tellStaff(
                $domain,
                NoticeKind::STAFF_NO_PRICE,
                $dates,
                'A domain can\'t be renewed automatically',
                sprintf('%s has automatic renewal on and expires %s, but its ending has no one-year renewal price. Give the ending a renewal cost and an active markup rule, or renew it by hand.', $domain->name, $dates->expiresAt->toDateString()),
            );

            return null;
        }

        $account = $domain->account()->firstOrFail();

        if ($account->creditBalanceCents() < $quote->priceCents) {
            return $this->short($domain, $dates);
        }

        try {
            $order = DB::transaction(function () use ($domain, $dates, $quote): ?Order {
                // The claim comes first: two runs at once can't both renew for the same expiry date.
                if (! $this->notices->record($domain, NoticeKind::AUTO_RENEWED, $dates)) {
                    return null;
                }

                return $this->orders->place(
                    $domain,
                    null,
                    OrderItemType::Renew,
                    1,
                    $quote,
                    PaymentGateway::AccountCredit,
                    $this->methods->paymentHours(PaymentGateway::AccountCredit),
                    ['automatic' => true],
                );
            });
        } catch (InsufficientCredit) {
            // Spent in the meantime: nothing was saved, the claim included.
            return $this->short($domain, $dates);
        }

        if ($order === null) {
            return null;
        }

        $this->notices->deliver($domain, NoticeKind::AUTO_RENEWED, $dates, [
            'order' => $order->uuid,
            'charged_cents' => $order->total_cents,
            'credit_after_cents' => $account->creditBalanceCents(),
        ], toHolder: false);

        return 'renewed';
    }

    /**
     * @return 'short'
     */
    private function short(Domain $domain, ExpiryDates $dates): string
    {
        $this->notices->send($domain, NoticeKind::CREDIT_SHORT, $dates, toHolder: false);

        return 'short';
    }
}
