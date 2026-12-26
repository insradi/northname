<?php

use App\Billing\Income\IncomeReport;
use App\Billing\Income\IncomeReportPdf;
use App\Billing\Income\IncomeWatch;
use App\Billing\Ledger;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Enums\RegistryBackend;
use App\Filament\Pages\IncomeReportPage;
use App\Filament\Widgets\IncomeWatchOverview;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\IncomeThresholdAlert;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\Tld;
use App\Models\User;
use App\Settings\Groups\BillingSettings;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * P54: the VAT registration threshold watch and the yearly income summary for the accountant. Only sums, so the
 * tests check they are exactly the seeded orders' figures, and that the warnings fire at exactly the right totals.
 */

beforeEach(function () {
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
});

/**
 * A paid order for one domain: the order, a paid payment request, the payment received on $paidAt, and the item.
 */
function incomeSale(Account $account, string $paidAt, Tld $tld, int $amount, ?int $cost, PaymentGateway $gateway, OrderItemStatus $status = OrderItemStatus::Completed): OrderItem
{
    $order = Order::factory()->for($account)->create([
        'status' => OrderStatus::Completed,
        'subtotal_cents' => $amount,
        'total_cents' => $amount,
        'placed_at' => $paidAt,
        'paid_at' => $paidAt,
    ]);

    incomePaidRequest($order, $amount, $gateway, $paidAt);

    return OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'amount_cents' => $amount,
        'cost_cents' => $cost,
        'status' => $status,
    ]);
}

/**
 * An account credit top-up, paid on $paidAt: money received, but not a sale.
 */
function incomeTopUp(Account $account, string $paidAt, int $amount, PaymentGateway $gateway): Order
{
    $order = Order::factory()->for($account)->create([
        'status' => OrderStatus::Completed,
        'subtotal_cents' => $amount,
        'total_cents' => $amount,
        'placed_at' => $paidAt,
        'paid_at' => $paidAt,
    ]);

    OrderItem::factory()->for($order)->create([
        'type' => OrderItemType::CreditTopUp,
        'tld_id' => null,
        'domain_name' => null,
        'years' => null,
        'amount_cents' => $amount,
        'cost_cents' => null,
        'status' => OrderItemStatus::Completed,
    ]);

    incomePaidRequest($order, $amount, $gateway, $paidAt);

    return $order;
}

function incomePaidRequest(Order $order, int $amount, PaymentGateway $gateway, string $paidAt): Payment
{
    $request = PaymentRequest::query()->create([
        'account_id' => $order->account_id,
        'order_id' => $order->id,
        'gateway' => $gateway,
        'status' => PaymentRequestStatus::Paid,
        'amount_cents' => $amount,
        'paid_at' => $paidAt,
    ]);

    return Payment::factory()->create([
        'account_id' => $order->account_id,
        'payment_request_id' => $request->id,
        'gateway' => $gateway,
        'amount_cents' => $amount,
        'received_at' => $paidAt,
    ]);
}

function incomePayment(OrderItem $item): Payment
{
    return Payment::query()->whereHas('paymentRequest', fn ($query) => $query->where('order_id', $item->order_id))->sole();
}

/**
 * A refund made now (travel to its day first). Completed ones are processed now; waiting ones only opened.
 */
function incomeRefund(int $amount, RefundMethod $method, RefundStatus $status, ?OrderItem $item = null, ?Payment $payment = null, ?Account $account = null): Refund
{
    return Refund::create([
        'account_id' => $account->id ?? $payment->account_id ?? $item?->order()->value('account_id'),
        'payment_id' => $payment?->id,
        'order_item_id' => $item?->id,
        'method' => $method,
        'status' => $status,
        'amount_cents' => $amount,
        'currency' => 'EUR',
        'reason' => 'Test',
        'processed_at' => $status === RefundStatus::Completed ? now() : null,
    ]);
}

function incomeThreshold(int $euros): void
{
    app(SettingsRepository::class)->set('billing', 'vat_threshold_eur', $euros, null);
}

/**
 * A year of trading, 2026, seen from 15 September 2026, with every case the summary has to get right.
 *
 * Expected, per month (sales / refunds / wholesale cost, in cents):
 * January 2798 / 1599 / 2100, February 2599 / 0 / 2000, March 1698 / 1199 / 199, April 1599 / 0 / 1200,
 * May 0 / 500 / 0, June 1599 / 0 / 1200, July 1199 / 0 / 900, August 1199 / 0 / 0, the rest nothing.
 */
function incomeYear2026(): void
{
    $fi = Tld::factory()->fi()->create();
    $ax = Tld::factory()->ax()->create();
    $com = Tld::factory()->create(['name' => 'com']);
    $ovh = Tld::factory()->create(['name' => 'ovh', 'backend' => RegistryBackend::Ovh]);
    $anna = Account::factory()->create();
    $bert = Account::factory()->create();
    $cleo = Account::factory()->create();
    $ledger = app(Ledger::class);

    // December 2025: a sale refunded to account credit on 5 January 2026. A refund counts when it completes.
    $december = incomeSale($anna, '2025-12-20 10:00:00', $fi, 1599, 1200, PaymentGateway::BankTransfer);
    test()->travelTo('2026-01-05 09:00:00');
    incomeRefund(1599, RefundMethod::AccountCredit, RefundStatus::Completed, item: $december);
    $ledger->credit($anna, 1599, LedgerEntryType::Refund, 'Refund');

    // January: a .fi by bank transfer, a .com by PayPal.
    incomeSale($anna, '2026-01-10 10:00:00', $fi, 1599, 1200, PaymentGateway::BankTransfer);
    incomeSale($bert, '2026-01-20 10:00:00', $com, 1199, 900, PaymentGateway::PayPal);

    // February: an .ax paid in bitcoin.
    incomeSale($bert, '2026-02-05 10:00:00', $ax, 2599, 2000, PaymentGateway::Btcpay);

    // March: an .ovh paid from account credit (a sale, but no money arrives), and a .com the registry refused,
    // refunded to account credit the next day: sold, refunded, no cost.
    test()->travelTo('2026-03-01 10:00:00');
    incomeSale($anna, '2026-03-01 10:00:00', $ovh, 499, 199, PaymentGateway::AccountCredit);
    $ledger->debit($anna, 499, LedgerEntryType::OrderPayment, 'Order paid from account credit');
    $refused = incomeSale($bert, '2026-03-03 10:00:00', $com, 1199, 900, PaymentGateway::BankTransfer, OrderItemStatus::Refunded);
    test()->travelTo('2026-03-04 09:00:00');
    incomeRefund(1199, RefundMethod::AccountCredit, RefundStatus::Completed, item: $refused);
    $ledger->credit($bert, 1199, LedgerEntryType::Refund, 'Refund');

    // April: a 50 € top-up by PayPal is money received but no sale; then a .fi by PayPal...
    test()->travelTo('2026-04-02 10:00:00');
    incomeTopUp($cleo, '2026-04-02 10:00:00', 5000, PaymentGateway::PayPal);
    $ledger->credit($cleo, 5000, LedgerEntryType::TopUp, 'Account credit top-up');
    $goodwill = incomeSale($cleo, '2026-04-15 10:00:00', $fi, 1599, 1200, PaymentGateway::PayPal);

    // ...5 € of which went back to PayPal as goodwill in May.
    test()->travelTo('2026-05-02 10:00:00');
    incomeRefund(500, RefundMethod::OriginalMethod, RefundStatus::Completed, payment: incomePayment($goodwill));

    // June: a .fi whose bank refund is decided but not sent yet: reported, not subtracted.
    $waiting = incomeSale($anna, '2026-06-01 10:00:00', $fi, 1599, 1200, PaymentGateway::BankTransfer);
    test()->travelTo('2026-06-03 10:00:00');
    incomeRefund(1599, RefundMethod::BankTransfer, RefundStatus::Pending, payment: incomePayment($waiting));

    // July: 20 € of credit paid out on request gives back a prepayment, not a sale. A .com whose PayPal payment the
    // payer later took back (a chargeback) stays in the sales: the domain was delivered.
    test()->travelTo('2026-07-01 10:00:00');
    $ledger->debit($cleo, 2000, LedgerEntryType::Withdrawal, 'Credit paid out on request');
    test()->travelTo('2026-07-02 10:00:00');
    incomeRefund(2000, RefundMethod::CreditWithdrawal, RefundStatus::Completed, account: $cleo);
    $chargeback = incomeSale($bert, '2026-07-10 10:00:00', $com, 1199, 900, PaymentGateway::PayPal);
    incomePayment($chargeback)->update(['status' => PaymentStatus::Reversed]);

    // August: paid, still being registered: a sale whose cost isn't counted yet.
    incomeSale($cleo, '2026-08-20 10:00:00', $com, 1199, 900, PaymentGateway::BankTransfer, OrderItemStatus::Provisioning);

    // September: an order nobody paid for is no sale.
    OrderItem::factory()->for(Order::factory()->for($cleo)->create(['total_cents' => 10000]))->for($com)->create(['amount_cents' => 10000]);

    test()->travelTo('2026-09-15 12:00:00');
}

it('adds up a year month by month, exactly as the orders were paid and refunded', function () {
    incomeYear2026();

    $report = app(IncomeReport::class)->forYear(2026);

    expect(array_map(fn ($month): array => [$month->salesCents, $month->refundsCents, $month->costCents()], $report->months))
        ->toBe([
            [2798, 1599, 2100],
            [2599, 0, 2000],
            [1698, 1199, 199],
            [1599, 0, 1200],
            [0, 500, 0],
            [1599, 0, 1200],
            [1199, 0, 900],
            [1199, 0, 0],
            [0, 0, 0],
            [0, 0, 0],
            [0, 0, 0],
            [0, 0, 0],
        ])
        ->and($report->salesCents())->toBe(12691)
        ->and($report->refundsCents())->toBe(3298)
        ->and($report->netSalesCents())->toBe(9393)
        ->and($report->costCents())->toBe(7599)
        ->and($report->marginCents())->toBe(1794)
        ->and($report->months[0]->marginCents())->toBe(-901)
        ->and($report->costByRegistry())->toBe(['fi_epp' => 3600, 'ax_manual' => 2000, 'dynadot' => 1800, 'ovh' => 199])
        ->and($report->complete)->toBeFalse()
        ->and($report->period())->toBe('1 January to 15 September 2026');
});

it('keeps what is not a sale apart, and says what is not in the sums yet', function () {
    incomeYear2026();

    $report = app(IncomeReport::class)->forYear(2026);

    // Top-ups are money received; an order paid from credit is not, because no money moved.
    expect($report->receivedByMethod)->toBe(['paypal' => 8997, 'btcpay' => 2599, 'bank_transfer' => 5596])
        ->and($report->receivedCents())->toBe(17192)
        ->and($report->creditHeldAtStartCents)->toBe(0)
        ->and($report->creditHeldAtEndCents)->toBe(5299)
        ->and($report->pendingRefunds)->toBe(1)
        ->and($report->pendingRefundsCents)->toBe(1599)
        ->and($report->chargebacks)->toBe(1)
        ->and($report->chargebacksCents)->toBe(1199)
        ->and($report->inProgress)->toBe(1)
        ->and($report->inProgressSalesCents)->toBe(1199)
        ->and($report->inProgressCostCents)->toBe(900)
        ->and($report->missingCosts)->toBe(0)
        ->and($report->vatCents)->toBe(0)
        ->and($report->notes())->toHaveCount(3)
        ->and($report->notes()[0])->toContain('€15.99')->toContain('not subtracted')
        ->and($report->notes()[1])->toContain('chargebacks')
        ->and($report->notes()[2])->toContain('still being delivered');
});

it('counts a finished year whole, and a refund in the year it was made', function () {
    incomeYear2026();

    $previous = app(IncomeReport::class)->forYear(2025);

    expect($previous->complete)->toBeTrue()
        ->and($previous->period())->toBe('1 January to 31 December 2025')
        ->and($previous->salesCents())->toBe(1599)
        ->and($previous->refundsCents())->toBe(0)
        ->and($previous->months[11]->costCents())->toBe(1200)
        ->and(app(IncomeReport::class)->netSalesCents(2025))->toBe(1599)
        ->and(app(IncomeReport::class)->netSalesCents(2026))->toBe(9393);
});

it('exports the year as CSV, line for line', function () {
    incomeYear2026();

    $csv = app(IncomeReport::class)->csv(app(IncomeReport::class)->forYear(2026));

    expect($csv)->toBe(implode("\n", [
        'month;sales_eur;refunds_eur;net_sales_eur;wholesale_cost_eur;gross_margin_eur;cost_traficom_eur;cost_ax_eur;cost_dynadot_eur;cost_ovh_eur;cost_other_eur',
        '2026-01;27.98;15.99;11.99;21.00;-9.01;12.00;0.00;9.00;0.00;0.00',
        '2026-02;25.99;0.00;25.99;20.00;5.99;0.00;20.00;0.00;0.00;0.00',
        '2026-03;16.98;11.99;4.99;1.99;3.00;0.00;0.00;0.00;1.99;0.00',
        '2026-04;15.99;0.00;15.99;12.00;3.99;12.00;0.00;0.00;0.00;0.00',
        '2026-05;0.00;5.00;-5.00;0.00;-5.00;0.00;0.00;0.00;0.00;0.00',
        '2026-06;15.99;0.00;15.99;12.00;3.99;12.00;0.00;0.00;0.00;0.00',
        '2026-07;11.99;0.00;11.99;9.00;2.99;0.00;0.00;9.00;0.00;0.00',
        '2026-08;11.99;0.00;11.99;0.00;11.99;0.00;0.00;0.00;0.00;0.00',
        '2026-09;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00',
        '2026-10;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00',
        '2026-11;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00',
        '2026-12;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00;0.00',
        'TOTAL;126.91;32.98;93.93;75.99;17.94;36.00;20.00;18.00;1.99;0.00',
        '',
        'item;eur;note',
        'received_paypal;89.97;money received, account credit top-ups included',
        'received_btcpay;25.99;money received, account credit top-ups included',
        'received_bank_transfer;55.96;money received, account credit top-ups included',
        'gateway_fees;;not recorded by Northname: see the PayPal and bank statements',
        'account_credit_held_at_start;0.00;on 1 January 2026: paid in advance by customers and not spent yet, with bonus credit not spent yet',
        'account_credit_held_at_end;52.99;on 15 September 2026: paid in advance by customers and not spent yet, with bonus credit not spent yet',
        'promo_code_discounts;0.00;taken off the sales already',
        'bonus_credit_given;0.00;account credit given for invitations: orders paid with it are in the sales though nobody paid that part',
        'refunds_pending;15.99;1 refund(s) not completed yet: not subtracted',
        'chargebacks;11.99;1 payment(s) taken back by the payer: not subtracted',
        'in_progress_sales;11.99;1 paid item(s) not delivered yet: in the sales without their cost',
        'in_progress_cost;9.00;the cost at checkout of those items',
        'missing_cost;;0 delivered item(s) without a recorded cost: left out of the wholesale cost',
        'vat_charged;0.00;VAT on the invoices less credit notes',
        'vat_registration_threshold;20000.00;from Settings, Billing: sales less refunds are 0 % of it',
    ])."\n");
});

it('writes the summary as a PDF for the accountant', function () {
    incomeYear2026();
    $report = app(IncomeReport::class)->forYear(2026);

    $html = app(IncomeReportPdf::class)->html($report);
    $pdf = app(IncomeReportPdf::class)->render($report);

    expect($html)->toContain('Income summary 2026')
        ->toContain('1 January to 15 September 2026 (the year is not over yet)')
        ->toContain('€126.91')
        ->toContain('€93.93')
        ->toContain('€17.94')
        ->toContain('Traficom (.fi)')
        ->toContain('€52.99')
        ->toContain('nothing in this summary is tax advice')
        ->and(substr($pdf, 0, 4))->toBe('%PDF')
        ->and(strlen($pdf))->toBeGreaterThan(3000);
});

it('says so when a delivered item has no cost on record, instead of counting it as free', function () {
    $this->travelTo('2026-05-10 12:00:00');
    incomeSale(Account::factory()->create(), '2026-05-01 10:00:00', Tld::factory()->create(), 1500, null, PaymentGateway::BankTransfer);

    $report = app(IncomeReport::class)->forYear(2026);

    expect($report->missingCosts)->toBe(1)
        ->and($report->salesCents())->toBe(1500)
        ->and($report->costCents())->toBe(0)
        ->and($report->notes())->toBe(['1 delivered item(s) have no cost recorded at checkout, so their cost is missing from the wholesale cost.']);
});

it('warns staff once at 75 %, at 90 % and when the threshold is passed, at exactly those totals', function () {
    incomeThreshold(100);
    $this->travelTo('2026-03-01 12:00:00');
    $account = Account::factory()->create();
    $tld = Tld::factory()->create();
    $sell = fn (int $cents) => incomeSale($account, '2026-03-01 10:00:00', $tld, $cents, 0, PaymentGateway::BankTransfer);
    $watch = app(IncomeWatch::class);

    $sell(7499);
    expect($watch->check())->toBeNull();

    $sell(1); // 75,00 €
    expect($watch->check())->toBe(75)
        ->and($watch->check())->toBeNull();

    $sell(1499); // 89,99 €
    expect($watch->check())->toBeNull();

    $sell(1); // 90,00 €
    expect($watch->check())->toBe(90);

    $sell(999); // 99,99 €
    expect($watch->check())->toBeNull();

    $sell(1); // 100,00 €
    expect($watch->check())->toBe(100);

    $sent = $this->staff->notifications()->get()->pluck('data');

    expect($sent)->toHaveCount(3)
        ->and($sent->pluck('title')->sort()->values()->all())->toBe([
            'Sales in 2026 have passed the VAT registration threshold',
            'Sales in 2026 have reached 75 % of the VAT registration threshold',
            'Sales in 2026 have reached 90 % of the VAT registration threshold',
        ])
        ->and($sent->firstWhere('title', 'Sales in 2026 have passed the VAT registration threshold')['status'] ?? null)->toBe('danger')
        ->and($sent->firstWhere('title', 'Sales in 2026 have reached 75 % of the VAT registration threshold')['status'] ?? null)->toBe('warning')
        ->and((string) json_encode($sent->all()))->toContain('Ask an accountant')->toContain('not tax advice')
        ->and(IncomeThresholdAlert::query()->orderBy('level_percent')->pluck('level_percent')->all())->toBe([75, 90, 100])
        ->and(AuditLog::query()->where('event', 'billing.vat_threshold')->count())->toBe(3);
});

it('sends one warning, for the highest level, when sales jump past several at once', function () {
    incomeThreshold(100);
    $this->travelTo('2026-03-01 12:00:00');
    incomeSale(Account::factory()->create(), '2026-03-01 10:00:00', Tld::factory()->create(), 9500, 0, PaymentGateway::BankTransfer);

    expect(app(IncomeWatch::class)->check())->toBe(90)
        ->and($this->staff->notifications()->count())->toBe(1)
        ->and(IncomeThresholdAlert::query()->orderBy('level_percent')->pluck('level_percent')->all())->toBe([75, 90]);
});

it('counts refunds against the threshold, and starts again in a new year', function () {
    incomeThreshold(100);
    $this->travelTo('2026-11-01 12:00:00');
    $sale = incomeSale(Account::factory()->create(), '2026-11-01 10:00:00', Tld::factory()->create(), 8000, 0, PaymentGateway::BankTransfer);
    incomeRefund(1000, RefundMethod::AccountCredit, RefundStatus::Completed, item: $sale);

    // 80 € sold, 10 € given back: 70 € is under 75 %.
    expect(app(IncomeWatch::class)->status(2026))->toMatchArray(['sales_cents' => 7000, 'percent' => 70, 'applies' => true])
        ->and(app(IncomeWatch::class)->check())->toBeNull();

    $this->travelTo('2027-01-02 12:00:00');
    incomeSale(Account::factory()->create(), '2027-01-02 10:00:00', Tld::factory()->create(), 7500, 0, PaymentGateway::BankTransfer);

    expect(app(IncomeWatch::class)->check())->toBe(75)
        ->and(IncomeThresholdAlert::query()->sole()->year)->toBe(2027);
});

it('stays quiet while VAT is charged, because the threshold no longer applies', function () {
    incomeThreshold(100);
    app(SettingsRepository::class)->set('billing', 'vat_enabled', true, null);
    $this->travelTo('2026-03-01 12:00:00');
    incomeSale(Account::factory()->create(), '2026-03-01 10:00:00', Tld::factory()->create(), 20000, 0, PaymentGateway::BankTransfer);

    expect(app(IncomeWatch::class)->check())->toBeNull()
        ->and(app(IncomeWatch::class)->status(2026)['applies'])->toBeFalse()
        ->and(IncomeThresholdAlert::query()->count())->toBe(0)
        ->and($this->staff->notifications()->count())->toBe(0);
});

it('compares with 20 000 € unless Settings → Billing says otherwise', function () {
    expect(app(BillingSettings::class)->vatThresholdCents())->toBe(2000000);

    incomeThreshold(30000);

    expect(app(BillingSettings::class)->vatThresholdCents())->toBe(3000000);

    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->get('/admin/settings/billing')->assertOk()->assertSee('VAT registration threshold (€)');
});

it('runs the watch from the scheduler and says where sales stand', function () {
    incomeThreshold(100);
    $this->travelTo('2026-03-01 12:00:00');
    incomeSale(Account::factory()->create(), '2026-03-01 10:00:00', Tld::factory()->create(), 8000, 0, PaymentGateway::BankTransfer);

    $this->artisan('billing:income-watch')
        ->expectsOutputToContain('Sales in 2026 so far: €80.00, 80 % of the €100.00 VAT registration threshold. Staff have been warned (75 %).')
        ->assertSuccessful();

    $this->artisan('billing:income-watch')
        ->expectsOutputToContain('80 % of the €100.00 VAT registration threshold.')
        ->doesntExpectOutputToContain('Staff have been warned')
        ->assertSuccessful();
});

it('exports a year from the command line, last year by default, and a PDF only into a file', function () {
    incomeYear2026();

    $this->artisan('billing:income-export', ['--year' => 2026])
        ->expectsOutputToContain('2026-01;27.98;15.99;11.99;21.00;-9.01;12.00;0.00;9.00;0.00;0.00')
        ->expectsOutputToContain('TOTAL;126.91;32.98;93.93;75.99;17.94;36.00;20.00;18.00;1.99;0.00')
        ->assertSuccessful();

    // Last year is the one a tax return is for.
    $this->artisan('billing:income-export')
        ->expectsOutputToContain('2025-12;15.99;0.00;15.99;12.00;3.99;12.00;0.00;0.00;0.00;0.00')
        ->assertSuccessful();

    $this->artisan('billing:income-export', ['--year' => 2026, '--format' => 'pdf'])->assertFailed();
    $this->artisan('billing:income-export', ['--format' => 'xlsx'])->assertFailed();
    $this->artisan('billing:income-export', ['--year' => 2031])->assertFailed();

    $path = (string) tempnam(sys_get_temp_dir(), 'income');
    $this->artisan('billing:income-export', ['--year' => 2026, '--format' => 'pdf', '--path' => $path])->assertSuccessful();

    expect(substr((string) file_get_contents($path), 0, 4))->toBe('%PDF');

    unlink($path);
});

it('shows a year on Billing → Income and downloads it as CSV and PDF', function () {
    incomeYear2026();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->get('/admin/income')
        ->assertOk()
        ->assertSee('€126.91')
        ->assertSee('Traficom (.fi)')
        ->assertSee('still being delivered');

    $this->get('/admin/income?year=2025')->assertOk()->assertSee('1 January to 31 December 2025');

    Livewire::test(IncomeReportPage::class)
        ->assertSet('year', 2026)
        ->call('downloadCsv')
        ->assertFileDownloaded('northname-income-2026.csv');

    Livewire::test(IncomeReportPage::class)
        ->set('year', 2025)
        ->call('downloadPdf')
        ->assertFileDownloaded('northname-income-2025.pdf');

    $this->actingAs(User::factory()->create())->get('/admin/income')->assertForbidden();
});

it('puts this year and last year against the threshold on the dashboard', function () {
    incomeYear2026();
    incomeThreshold(100);
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(IncomeWatchOverview::class)
        ->assertSee('2026 so far')
        ->assertSee('€93.93')
        ->assertSee('93 % of the €100.00 threshold')
        ->assertSee('€15.99')
        ->assertSee('15 % of the €100.00 threshold');

    app(SettingsRepository::class)->set('billing', 'vat_enabled', true, null);

    Livewire::test(IncomeWatchOverview::class)->assertSee('VAT is charged, so the threshold no longer applies');

    $this->get('/admin')->assertOk();
});
