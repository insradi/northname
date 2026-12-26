<?php

namespace App\Billing\Income;

use App\Demo\Demo;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Enums\RegistryBackend;
use App\Models\Order;
use App\Settings\Groups\BillingSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What Northname sold, gave back and paid its registries in a calendar year (P54): the figures behind the VAT
 * threshold watch and the yearly summary for the shop's accountant. Sums of Northname's own records only: no tax is
 * worked out here, and none of it is tax advice.
 *
 * - **Sales** are the domains in paid orders, on the day the order was paid, at what the customer paid: promo codes (P71) are off
 *   already. Account credit top-ups are not sales: they are money paid in advance, which becomes a sale when the credit is
 *   spent on an order. Credit given for an invitation becomes one too, although nobody paid it, so what was given is reported
 *   beside the sums.
 * - **Refunds** are completed refunds of those orders (to account credit, to the payment method or by bank
 *   transfer), on the day they completed, whichever year the order was paid in. Credit paid out on request and
 *   refunded top-ups give back prepayments, not sales. A refund still waiting is reported beside the sums, never
 *   subtracted.
 * - **Wholesale cost** is the registry's cost recorded at checkout, for what was actually delivered, in the month the
 *   order was paid, so a month's margin compares like with like.
 *
 * Amounts are as charged: without VAT while VAT is off, as at launch. If VAT is ever charged, the VAT on the year's
 * invoices is reported beside them. Days are UTC, as on the invoices.
 */
class IncomeReport
{
    /** A payment in one of these states is money that arrived, whatever happened to it afterwards. */
    private const RECEIVED = [
        PaymentStatus::Completed->value,
        PaymentStatus::PartiallyRefunded->value,
        PaymentStatus::Refunded->value,
        PaymentStatus::Reversed->value,
    ];

    /** The CSV column for each registry's cost, in the order of IncomeYear::REGISTRIES. */
    private const COST_COLUMNS = [
        RegistryBackend::FiEpp->value => 'cost_traficom_eur',
        RegistryBackend::AxManual->value => 'cost_ax_eur',
        RegistryBackend::Dynadot->value => 'cost_dynadot_eur',
        RegistryBackend::Ovh->value => 'cost_ovh_eur',
        IncomeYear::OTHER => 'cost_other_eur',
    ];

    public function __construct(private readonly BillingSettings $settings) {}

    /**
     * Sales less refunds from 1 January to now, or to the end of a year that is over: the figure the VAT
     * registration threshold is about.
     */
    public function netSalesCents(int $year): int
    {
        [$from, $until] = $this->span($year);

        $refunds = array_sum(array_column($this->refunds(RefundStatus::Completed, $from, $until), 'cents'));

        return (int) $this->soldItems($from, $until)->sum('order_items.amount_cents') - $refunds;
    }

    public function forYear(int $year): IncomeYear
    {
        [$from, $until, $complete] = $this->span($year);

        $sales = array_fill(1, 12, 0);
        $refunds = array_fill(1, 12, 0);
        $costs = [];
        $inProgress = 0;
        $inProgressSales = 0;
        $inProgressCost = 0;
        $missingCosts = 0;

        $items = $this->soldItems($from, $until)
            ->leftJoin('tlds', 'tlds.id', '=', 'order_items.tld_id')
            ->get(['order_items.amount_cents', 'order_items.cost_cents', 'order_items.status', 'tlds.backend', 'orders.paid_at']);

        foreach ($items as $item) {
            $month = CarbonImmutable::parse((string) $item->paid_at)->month;
            $amount = (int) $item->amount_cents;
            $status = OrderItemStatus::tryFrom((string) $item->status);
            $sales[$month] += $amount;

            if ($status === OrderItemStatus::Completed && $item->cost_cents === null) {
                $missingCosts++;
            } elseif ($status === OrderItemStatus::Completed) {
                $registry = is_string($item->backend) && array_key_exists($item->backend, IncomeYear::REGISTRIES) ? $item->backend : IncomeYear::OTHER;
                $costs[$month][$registry] = ($costs[$month][$registry] ?? 0) + (int) $item->cost_cents;
            } elseif ($status === OrderItemStatus::Pending || $status === OrderItemStatus::Provisioning) {
                $inProgress++;
                $inProgressSales += $amount;
                $inProgressCost += (int) $item->cost_cents;
            }
        }

        foreach ($this->refunds(RefundStatus::Completed, $from, $until) as $refund) {
            $refunds[$refund['at']->month] += $refund['cents'];
        }

        $months = [];

        foreach (range(1, 12) as $month) {
            $months[] = new IncomeMonth($month, $sales[$month], $refunds[$month], $costs[$month] ?? []);
        }

        $pending = $this->refunds(RefundStatus::Pending, $from, $until);
        $chargebacks = DB::table('payments')
            ->where('status', PaymentStatus::Reversed->value)
            ->where('gateway', '!=', PaymentGateway::AccountCredit->value)
            ->whereBetween('received_at', [$from, $until]);

        return new IncomeYear(
            year: $year,
            from: $from,
            until: $until,
            complete: $complete,
            months: $months,
            receivedByMethod: $this->receivedByMethod($from, $until),
            creditHeldAtStartCents: $this->creditHeldCents('<', $from),
            creditHeldAtEndCents: $this->creditHeldCents('<=', $until),
            pendingRefunds: count($pending),
            pendingRefundsCents: array_sum(array_column($pending, 'cents')),
            chargebacks: (clone $chargebacks)->count(),
            chargebacksCents: (int) $chargebacks->sum('amount_cents'),
            inProgress: $inProgress,
            inProgressSalesCents: $inProgressSales,
            inProgressCostCents: $inProgressCost,
            missingCosts: $missingCosts,
            vatCents: (int) DB::table('invoices')->whereBetween('issued_at', [$from, $until])->sum('vat_cents')
                - (int) DB::table('credit_notes')->whereBetween('issued_at', [$from, $until])->sum('vat_cents'),
            thresholdCents: $this->settings->vatThresholdCents(),
            discountsCents: (int) $this->soldItems($from, $until)->sum('order_items.discount_cents'),
            bonusCents: (int) DB::table('ledger_entries')->where('type', LedgerEntryType::Bonus->value)->whereBetween('created_at', [$from, $until])->sum('amount_cents'),
        );
    }

    /**
     * The summary as CSV for a spreadsheet: the months and a TOTAL row, then the figures that sit beside them, one
     * per line. Semicolons, dots for decimals and plain ASCII, like the OSS export.
     */
    public function csv(IncomeYear $report): string
    {
        $eur = fn (int $cents): string => number_format($cents / 100, 2, '.', '');
        $registries = array_keys(self::COST_COLUMNS);
        $lines = [implode(';', [
            'month', 'sales_eur', 'refunds_eur', 'net_sales_eur', 'wholesale_cost_eur', 'gross_margin_eur',
            ...array_values(self::COST_COLUMNS),
        ])];

        foreach ($report->months as $month) {
            $lines[] = implode(';', [
                sprintf('%d-%02d', $report->year, $month->month),
                $eur($month->salesCents),
                $eur($month->refundsCents),
                $eur($month->netSalesCents()),
                $eur($month->costCents()),
                $eur($month->marginCents()),
                ...array_map(fn (string $registry): string => $eur($month->costByRegistry[$registry] ?? 0), $registries),
            ]);
        }

        $totals = $report->costByRegistry();
        $lines[] = implode(';', [
            'TOTAL',
            $eur($report->salesCents()),
            $eur($report->refundsCents()),
            $eur($report->netSalesCents()),
            $eur($report->costCents()),
            $eur($report->marginCents()),
            ...array_map(fn (string $registry): string => $eur($totals[$registry] ?? 0), $registries),
        ]);

        $held = fn (CarbonImmutable $day): string => 'on '.$day->format('j F Y').': paid in advance by customers and not spent yet, with bonus credit not spent yet';
        $figures = [];

        foreach ($report->receivedByMethod as $method => $cents) {
            $figures[] = ["received_{$method}", $cents, 'money received, account credit top-ups included'];
        }

        $figures[] = ['gateway_fees', null, 'not recorded by Northname: see the PayPal and bank statements'];
        $figures[] = ['account_credit_held_at_start', $report->creditHeldAtStartCents, $held($report->from)];
        $figures[] = ['account_credit_held_at_end', $report->creditHeldAtEndCents, $held($report->until)];
        $figures[] = ['promo_code_discounts', $report->discountsCents, 'taken off the sales already'];
        $figures[] = ['bonus_credit_given', $report->bonusCents, 'account credit given for invitations: orders paid with it are in the sales though nobody paid that part'];
        $figures[] = ['refunds_pending', $report->pendingRefundsCents, sprintf('%d refund(s) not completed yet: not subtracted', $report->pendingRefunds)];
        $figures[] = ['chargebacks', $report->chargebacksCents, sprintf('%d payment(s) taken back by the payer: not subtracted', $report->chargebacks)];
        $figures[] = ['in_progress_sales', $report->inProgressSalesCents, sprintf('%d paid item(s) not delivered yet: in the sales without their cost', $report->inProgress)];
        $figures[] = ['in_progress_cost', $report->inProgressCostCents, 'the cost at checkout of those items'];
        $figures[] = ['missing_cost', null, sprintf('%d delivered item(s) without a recorded cost: left out of the wholesale cost', $report->missingCosts)];
        $figures[] = ['vat_charged', $report->vatCents, 'VAT on the invoices less credit notes'];
        $figures[] = ['vat_registration_threshold', $report->thresholdCents, sprintf('from Settings, Billing: sales less refunds are %d %% of it', $report->thresholdPercent())];

        $lines[] = '';
        $lines[] = 'item;eur;note';

        foreach ($figures as [$item, $cents, $note]) {
            $lines[] = implode(';', [$item, $cents === null ? '' : $eur($cents), $note]);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Order items that are sales: in an order paid between the two moments, and not account credit.
     */
    private function soldItems(CarbonInterface $from, CarbonInterface $until): Builder
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereBetween('orders.paid_at', [$from, $until])
            ->where('order_items.type', '!=', OrderItemType::CreditTopUp->value);
    }

    /**
     * Refunds of sales in the given state: completed ones dated by when they completed, waiting ones by when they
     * were opened. A refund belongs to a sale when its order was paid and isn't an account credit top-up.
     *
     * @return list<array{cents: int, at: CarbonImmutable}>
     */
    private function refunds(RefundStatus $status, CarbonInterface $from, CarbonInterface $until): array
    {
        $date = $status === RefundStatus::Completed ? 'refunds.processed_at' : 'refunds.created_at';

        $rows = DB::table('refunds')
            ->leftJoin('order_items', 'order_items.id', '=', 'refunds.order_item_id')
            ->leftJoin('payments', 'payments.id', '=', 'refunds.payment_id')
            ->leftJoin('payment_requests', 'payment_requests.id', '=', 'payments.payment_request_id')
            ->where('refunds.status', $status->value)
            ->where('refunds.method', '!=', RefundMethod::CreditWithdrawal->value)
            ->whereBetween($date, [$from, $until])
            ->get([
                'refunds.amount_cents',
                $date.' AS refunded_at',
                DB::raw('COALESCE(order_items.order_id, payment_requests.order_id) AS order_id'),
            ]);

        $sales = $this->salesOrders($rows->pluck('order_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->all());
        $refunds = [];

        foreach ($rows as $row) {
            if (isset($sales[(int) $row->order_id])) {
                $refunds[] = ['cents' => (int) $row->amount_cents, 'at' => CarbonImmutable::parse((string) $row->refunded_at)];
            }
        }

        return $refunds;
    }

    /**
     * Of these orders, the ones that were paid and are not account credit top-ups.
     *
     * @param  array<int>  $ids
     * @return array<int, true>
     */
    private function salesOrders(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $paid = Order::query()
            ->whereIn('id', $ids)
            ->whereNotNull('paid_at')
            ->whereDoesntHave('items', fn ($query) => $query->where('type', OrderItemType::CreditTopUp->value))
            ->pluck('id');

        $sales = [];

        foreach ($paid as $id) {
            $sales[(int) $id] = true;
        }

        return $sales;
    }

    /**
     * Money that reached Northname between the two moments, per way of paying. Top-ups and overpayments are in it;
     * orders paid from account credit are not, because no money moved.
     *
     * @return array<string, int>
     */
    private function receivedByMethod(CarbonInterface $from, CarbonInterface $until): array
    {
        // Only a demo has the test payment (P76).
        $methods = array_keys(array_diff_key(IncomeYear::METHODS, Demo::on() ? [] : [PaymentGateway::Demo->value => '']));
        $received = array_fill_keys($methods, 0);

        $rows = DB::table('payments')
            ->whereIn('status', self::RECEIVED)
            ->whereIn('gateway', $methods)
            ->whereBetween('received_at', [$from, $until])
            ->groupBy('gateway')
            ->get(['gateway', DB::raw('SUM(amount_cents) AS cents')]);

        foreach ($rows as $row) {
            $received[(string) $row->gateway] = (int) $row->cents;
        }

        return $received;
    }

    /**
     * The account credit customers held at a moment: every account's latest running balance, added up.
     *
     * @param  '<'|'<='  $operator  Before the moment, or up to and including it
     */
    private function creditHeldCents(string $operator, CarbonInterface $moment): int
    {
        $latest = DB::table('ledger_entries')
            ->selectRaw('MAX(id)')
            ->where('created_at', $operator, $moment)
            ->groupBy('account_id');

        return (int) DB::table('ledger_entries')->whereIn('id', $latest)->sum('balance_after_cents');
    }

    /**
     * From 1 January to now, or to the end of a year that is over, and whether it is over.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: bool}
     */
    private function span(int $year): array
    {
        $from = CarbonImmutable::createFromDate($year, 1, 1)->startOfDay();
        $end = $from->endOfYear();
        $now = CarbonImmutable::now();

        return $now->lessThan($end) ? [$from, $now, false] : [$from, $end, true];
    }
}
