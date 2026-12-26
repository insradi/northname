<?php

namespace App\Checkout;

use App\Checkout\Fraud\BrandLookalike;
use App\Checkout\Fraud\DisposableEmail;
use App\Checkout\Fraud\IpCountries;
use App\Checkout\Fraud\RiskAssessment;
use App\Checkout\Fraud\RiskSignal;
use App\Enums\OrderItemType;
use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use App\Models\Contact;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Settings\Groups\BillingSettings;
use App\Support\Localization\LocaleFormat;

/**
 * How risky an order looks (P47), scored when it is placed.
 *
 * Every signal is worth points and carries what was actually seen, and the evidence is kept on the order: a
 * decision to hold somebody's order has to be explainable months later. Above the threshold the paid order waits
 * for a person instead of registering; below it nothing changes at all.
 *
 * Three things this deliberately does **not** do. It never refuses an order by itself — the worst it does is ask a
 * person to look. It never calls an outside service about a customer: the country database and the throwaway-inbox
 * list live on this server. And it never blocks checkout, so a customer whose order looks odd still pays normally
 * and is simply told their order is being checked.
 */
class FraudScreening
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly DisposableEmail $disposable,
        private readonly IpCountries $countries,
        private readonly BrandLookalike $brands,
    ) {}

    /**
     * Scores an order and records the result on it.
     */
    public function screen(Order $order, ?string $ip = null): RiskAssessment
    {
        $ip ??= $order->risk_ip;

        if (! $this->settings->fraudScreeningEnabled()) {
            $order->update(['risk_status' => OrderRiskStatus::NotScreened, 'risk_ip' => $ip]);

            return new RiskAssessment(0, [], OrderRiskStatus::NotScreened);
        }

        $signals = $this->signals($order, $ip);
        $score = array_sum(array_map(fn (RiskSignal $signal): int => $signal->points, $signals));
        $status = $score >= $this->settings->fraudReviewScore() ? OrderRiskStatus::Review : OrderRiskStatus::Cleared;

        $order->update([
            'risk_score' => min($score, 65535),
            'risk_status' => $status,
            'risk_signals' => array_map(fn (RiskSignal $signal): array => $signal->toArray(), $signals),
            'risk_ip' => $ip,
        ]);

        return new RiskAssessment($score, $signals, $status);
    }

    /**
     * @return list<RiskSignal>
     */
    private function signals(Order $order, ?string $ip): array
    {
        $contact = $order->contact()->first();
        $user = $order->user()->first();

        return array_values(array_filter([
            $this->disposableEmail($user, $contact),
            $this->firstOrderValue($order),
            $this->orderVelocity($order),
            $this->paymentFailures($order),
            $this->countryMismatch($order, $contact, $ip),
            $this->brandLookalike($order),
            $this->reusedHolder($order, $contact),
            $this->reusedPromoCode($order, $contact),
        ]));
    }

    /**
     * A mailbox nobody has to answer for.
     */
    private function disposableEmail(?User $user, ?Contact $contact): ?RiskSignal
    {
        foreach ([$contact?->email, $user?->email] as $email) {
            if (is_string($email) && $this->disposable->isDisposable($email)) {
                return new RiskSignal('disposable_email', 25, sprintf('The address is at %s, a throwaway mailbox service.', (string) $this->disposable->domainOf($email)));
            }
        }

        return null;
    }

    /**
     * A big first order from an account nobody has dealt with before.
     */
    private function firstOrderValue(Order $order): ?RiskSignal
    {
        $limit = $this->settings->fraudFirstOrderCents();
        $earlier = Order::query()
            ->where('account_id', $order->account_id)
            ->whereKeyNot($order->id)
            ->whereNotNull('paid_at')
            ->exists();

        if ($earlier || $order->total_cents < $limit) {
            return null;
        }

        return new RiskSignal('large_first_order', 20, sprintf(
            'First order on this account, worth %s (the limit is %s).',
            LocaleFormat::money($order->total_cents, 'EUR', 'en'),
            LocaleFormat::money($limit, 'EUR', 'en'),
        ));
    }

    /**
     * A burst of orders from one account or one address.
     */
    private function orderVelocity(Order $order): ?RiskSignal
    {
        $since = now()->subHours(24);
        $limit = $this->settings->fraudOrdersPerDay();

        $byAccount = Order::query()
            ->where('account_id', $order->account_id)
            ->whereKeyNot($order->id)
            ->where('created_at', '>=', $since)
            ->count();

        $byIp = $order->risk_ip === null ? 0 : Order::query()
            ->where('risk_ip', $order->risk_ip)
            ->whereKeyNot($order->id)
            ->where('account_id', '!=', $order->account_id)
            ->where('created_at', '>=', $since)
            ->count();

        if ($byAccount < $limit && $byIp === 0) {
            return null;
        }

        return new RiskSignal('order_velocity', $byIp > 0 ? 30 : 15, $byIp > 0
            ? sprintf('%d order(s) from other accounts at the same address in 24 hours.', $byIp)
            : sprintf('%d earlier order(s) on this account in 24 hours (the limit is %d).', $byAccount, $limit));
    }

    /**
     * Payments that did not go through: the pattern of somebody working through stolen card numbers.
     */
    private function paymentFailures(Order $order): ?RiskSignal
    {
        $failed = Order::query()
            ->where('account_id', $order->account_id)
            ->where('created_at', '>=', now()->subHours(24))
            ->whereIn('status', [OrderStatus::Expired->value, OrderStatus::Cancelled->value])
            ->count();

        $limit = $this->settings->fraudFailedPaymentsPerDay();

        return $failed >= $limit
            ? new RiskSignal('payment_failures', 20, sprintf('%d order(s) from this account went unpaid or were cancelled in 24 hours.', $failed))
            : null;
    }

    /**
     * The holder says one country, the connection says another.
     */
    private function countryMismatch(Order $order, ?Contact $contact, ?string $ip): ?RiskSignal
    {
        $holder = strtoupper((string) $contact?->country_code);
        $fromIp = $this->countries->forIp($ip);

        if ($holder === '' || $fromIp === null || $holder === $fromIp) {
            return null;
        }

        return new RiskSignal('country_mismatch', 15, sprintf('The holder is in %s but the order was placed from %s.', $holder, $fromIp));
    }

    /**
     * A name that imitates a brand or a bank.
     */
    private function brandLookalike(Order $order): ?RiskSignal
    {
        foreach ($order->items()->get() as $item) {
            if ($item->type === OrderItemType::CreditTopUp || ! is_string($item->domain_name)) {
                continue;
            }

            $brand = $this->brands->match($item->domain_name);

            if ($brand !== null) {
                return new RiskSignal('brand_lookalike', 40, sprintf('%s looks like “%s”.', $item->domain_name, $brand));
            }
        }

        return null;
    }

    /**
     * A promo code that each customer may use only so often (P71), used again from another account by what looks like the same one.
     */
    private function reusedPromoCode(Order $order, ?Contact $contact): ?RiskSignal
    {
        if ($order->risk_ip === null && $contact === null) {
            return null;
        }

        $codes = PromoCode::query()
            ->whereNotNull('most_uses_each')
            ->whereHas('discounts', fn ($discount) => $discount->where('is_kept', false)->whereHas('orderItem', fn ($item) => $item->where('order_id', $order->id)))
            ->get();

        foreach ($codes as $code) {
            $others = Order::query()
                ->where('account_id', '!=', $order->account_id)
                ->whereHas('items.discounts', fn ($discount) => $discount->where('promo_code_id', $code->id)->where('is_kept', false))
                ->where(function ($query) use ($order, $contact): void {
                    if ($order->risk_ip !== null) {
                        $query->orWhere('risk_ip', $order->risk_ip);
                    }

                    if ($contact !== null) {
                        $query->orWhereHas('contact', function ($holder) use ($contact): void {
                            $holder->where(function ($same) use ($contact): void {
                                $same->where('email', $contact->email);

                                if (filled($contact->phone)) {
                                    $same->orWhere('phone', $contact->phone);
                                }
                            });
                        });
                    }
                })
                ->distinct()
                ->count('account_id');

            if ($others > 0) {
                return new RiskSignal('promo_code_reused', 25, sprintf('%s, meant for %d domain(s) of each customer, was also used by %d other account(s) with the same holder or from the same address.', $code->code, (int) $code->most_uses_each, $others));
            }
        }

        return null;
    }

    /**
     * The same holder details on an account that has nothing else to do with this one.
     */
    private function reusedHolder(Order $order, ?Contact $contact): ?RiskSignal
    {
        if ($contact === null) {
            return null;
        }

        // Not the holder of a domain that was moved to another account here (P66): that is how it got there.
        $matches = Contact::query()
            ->own()
            ->where('account_id', '!=', $order->account_id)
            ->where(function ($query) use ($contact): void {
                $query->where('email', $contact->email);

                if (filled($contact->phone)) {
                    $query->orWhere('phone', $contact->phone);
                }
            })
            ->distinct()
            ->count('account_id');

        return $matches > 0
            ? new RiskSignal('holder_reused', 20, sprintf('The holder’s email or phone is also on %d other account(s).', $matches))
            : null;
    }
}
