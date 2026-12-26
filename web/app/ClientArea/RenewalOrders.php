<?php

namespace App\ClientArea;

use App\Billing\InsufficientCredit;
use App\Checkout\Agreements;
use App\Enums\DomainContactRole;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\Domain;
use App\Models\Order;
use App\Models\User;
use App\Payments\PaymentRequests;
use App\Payments\PaymentSettlement;
use App\Pricing\Quote;
use App\Promotions\Discounts;
use App\Promotions\PromoProblem;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The order behind keeping a domain one already has (P40, P42): a renewal, or a restore from redemption. One item, or one
 * for each of several domains (P66), priced when it is placed, paid like any other order. Paying from account credit happens in the same transaction,
 * so a balance spent meanwhile leaves nothing behind (InsufficientCredit).
 *
 * The customer places it from the domain page; automatic renewal places it with no user at all.
 */
class RenewalOrders
{
    /** Item types that keep a name the account already has. */
    public const TYPES = [OrderItemType::Renew, OrderItemType::Restore];

    public function __construct(
        private readonly PaymentRequests $paymentRequests,
        private readonly PaymentSettlement $settlement,
        private readonly Agreements $agreements,
        private readonly Discounts $discounts,
    ) {}

    /**
     * @param  ?PaymentGateway  $gateway  Null only for an order that costs nothing
     * @param  array<string, mixed>  $audit  Extra context for the `order.placed` audit entry
     *
     * @throws InsufficientCredit When account credit was chosen and doesn't cover the order
     * @throws PromoProblem When somebody else took the last use of a promo code
     */
    public function place(
        Domain $domain,
        ?User $user,
        OrderItemType $type,
        int $years,
        Quote $quote,
        ?PaymentGateway $gateway,
        int $paymentHours,
        array $audit = [],
        ?string $ip = null,
    ): Order {
        return $this->placeMany($domain->account()->firstOrFail(), $user, $type, $years, [['domain' => $domain, 'quote' => $quote]], $gateway, $paymentHours, $audit, $ip);
    }

    /**
     * One order for several domains of an account, which are paid together (P66).
     *
     * @param  non-empty-list<array{domain: Domain, quote: Quote}>  $lines
     * @param  ?PaymentGateway  $gateway  Null only for an order that costs nothing
     * @param  array<string, mixed>  $audit  Extra context for the `order.placed` audit entry
     *
     * @throws InsufficientCredit When account credit was chosen and doesn't cover the order
     * @throws PromoProblem When somebody else took the last use of a promo code
     */
    public function placeMany(
        Account $account,
        ?User $user,
        OrderItemType $type,
        int $years,
        array $lines,
        ?PaymentGateway $gateway,
        int $paymentHours,
        array $audit = [],
        ?string $ip = null,
    ): Order {
        return DB::transaction(function () use ($account, $user, $type, $years, $lines, $gateway, $paymentHours, $audit, $ip): Order {
            if (! $this->discounts->claim(array_column($lines, 'quote'), $account)) {
                throw new PromoProblem(__('The total has changed. Check it, and order again.'));
            }

            $total = array_sum(array_map(fn (array $line): int => $line['quote']->priceCents, $lines));
            $discount = array_sum(array_map(fn (array $line): int => $line['quote']->discount?->cents() ?? 0, $lines));
            $order = Order::create([
                'account_id' => $account->id,
                'user_id' => $user?->id,
                'contact_id' => $this->buyer($account, array_column($lines, 'domain')),
                'status' => OrderStatus::PendingPayment,
                'currency' => 'EUR',
                'discount_cents' => $discount,
                'subtotal_cents' => $total,
                'vat_cents' => 0,
                'total_cents' => $total,
                'placed_at' => now(),
                'expires_at' => now()->addHours($paymentHours),
            ]);

            foreach ($lines as ['domain' => $domain, 'quote' => $quote]) {
                $item = $order->items()->create([
                    'type' => $type,
                    'tld_id' => $domain->tld_id,
                    'domain_id' => $domain->id,
                    'domain_name' => $domain->name,
                    'years' => $years,
                    'discount_cents' => $quote->discount?->cents() ?? 0,
                    'amount_cents' => $quote->priceCents,
                    'cost_cents' => $quote->costCents,
                    'status' => OrderItemStatus::Pending,
                ]);
                $this->discounts->record($item, $quote);
            }

            // The form asked for both (P50). Automatic renewal keeps to what the customer accepted before.
            if ($user !== null) {
                $this->agreements->record($order, $this->agreements->for(), $ip);
            }

            // With a promo code a renewal can cost nothing at all (P71).
            $request = $total === 0 ? null : $this->paymentRequests->open($order, $gateway ?? throw new LogicException('An order that costs something needs a way to pay.'));

            Audit::record('order.placed', $user, [
                'order' => $order->uuid,
                $type === OrderItemType::Restore ? 'restores' : 'renews' => implode(', ', array_map(fn (array $line): string => $line['domain']->name, $lines)),
                'years' => $years,
                'total_cents' => $total,
                'gateway' => $request?->gateway->value,
                ...$discount === 0 ? [] : ['discount_cents' => $discount],
            ] + $audit, $account->id);

            if ($request === null) {
                $this->settlement->nothingToPay($order);
            } elseif ($gateway === PaymentGateway::AccountCredit) {
                $this->settlement->payFromCredit($request, $user);
            }

            return $order;
        });
    }

    /**
     * Whose name goes on the invoice: the domain's holder, or the account's own details when the domains have different
     * holders, or one who only came along with a domain from another account (P66).
     *
     * @param  list<Domain>  $domains
     */
    private function buyer(Account $account, array $domains): ?int
    {
        $holders = [];

        foreach ($domains as $domain) {
            $holder = $domain->contacts()->wherePivot('role', DomainContactRole::Registrant->value)->first();

            if ($holder !== null && ! $holder->came_with_domain) {
                $holders[$holder->id] = $holder->id;
            }
        }

        $default = count($holders) === 1 ? null : $account->contacts()->own()->where('is_default', true)->value('id');

        return is_numeric($default) ? (int) $default : (array_values($holders)[0] ?? null);
    }

    /**
     * An unpaid renewal or restore of this domain, if one is already waiting.
     */
    public function waiting(Domain $domain): ?Order
    {
        return Order::query()
            ->where('account_id', $domain->account_id)
            ->where('status', OrderStatus::PendingPayment->value)
            ->whereHas('items', fn ($query) => $query
                ->whereIn('type', array_map(fn (OrderItemType $type): string => $type->value, self::TYPES))
                ->where('domain_id', $domain->id))
            ->latest('id')
            ->first();
    }
}
