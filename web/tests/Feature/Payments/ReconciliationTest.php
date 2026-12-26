<?php

use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\ReconciliationStatus;
use App\Filament\Pages\ReconciliationPage;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Payments\Reconciliation;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P36: every night, what PayPal and BTCPay say happened is compared with what Northname recorded. Nothing is
 * corrected automatically — a difference is for a person to look at.
 */

const RECONCILE_DAY = '2026-09-22';

beforeEach(function () {
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'paypal_client_id', 'sandbox-client', null);
    $settings->set('payments', 'paypal_client_secret', 'sandbox-secret', null);
    $settings->set('payments', 'btcpay_url', 'https://btcpay.test', null);
    $settings->set('payments', 'btcpay_store_id', 'STORE1', null);
    $settings->set('payments', 'btcpay_api_key', 'greenfield-key', null);

    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
});

/**
 * PayPal's transaction search and BTCPay's invoice list, with whatever each is supposed to have that day.
 *
 * @param  list<array{id: string, value: string, status?: string}>  $payPal
 * @param  list<array{id: string, amount: string, status?: string}>  $btcPay
 */
function fakeGatewayReports(array $payPal, array $btcPay, bool $payPalAllowed = true): void
{
    Http::fake(function (HttpRequest $request) use ($payPal, $btcPay, $payPalAllowed) {
        $url = $request->url();

        if (str_contains($url, '/v1/oauth2/token')) {
            return Http::response(['access_token' => 'test-token', 'expires_in' => 32400]);
        }

        if (str_contains($url, '/v1/reporting/transactions')) {
            if (! $payPalAllowed) {
                return Http::response(['name' => 'NOT_AUTHORIZED', 'message' => 'Transaction Search is not enabled', 'debug_id' => 'xyz'], 403);
            }

            return Http::response([
                'total_pages' => 1,
                'transaction_details' => array_map(fn (array $transaction): array => [
                    'transaction_info' => [
                        'transaction_id' => $transaction['id'],
                        'transaction_status' => $transaction['status'] ?? 'S',
                        'transaction_amount' => ['currency_code' => 'EUR', 'value' => $transaction['value']],
                    ],
                ], $payPal),
            ]);
        }

        if (str_contains($url, '/api/v1/stores/STORE1/invoices')) {
            return Http::response(array_map(fn (array $invoice): array => [
                'id' => $invoice['id'],
                'storeId' => 'STORE1',
                'amount' => $invoice['amount'],
                'currency' => 'EUR',
                'status' => $invoice['status'] ?? 'Settled',
            ], $btcPay));
        }

        return Http::response([], 404);
    });
}

function recordedPayment(PaymentGateway $gateway, string $reference, int $cents): Payment
{
    return Payment::factory()->create([
        'gateway' => $gateway,
        'gateway_reference' => $reference,
        'status' => PaymentStatus::Completed,
        'amount_cents' => $cents,
        'received_at' => CarbonImmutable::parse(RECONCILE_DAY)->setTime(12, 0),
    ]);
}

it('says a day balances when both sides agree', function () {
    recordedPayment(PaymentGateway::PayPal, 'CAPTURE-1', 1199);
    recordedPayment(PaymentGateway::Btcpay, 'INV1:1599', 1599);
    fakeGatewayReports([['id' => 'CAPTURE-1', 'value' => '11.99']], [['id' => 'INV1', 'amount' => '15.99']]);

    $runs = app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY));

    expect($runs)->toHaveCount(2);

    foreach ($runs as $run) {
        expect($run->status)->toBe(ReconciliationStatus::Balanced)
            ->and($run->differences)->toBeNull();
    }

    Notification::assertNothingSent();
});

it('adds up the parts of one bitcoin invoice before comparing', function () {
    // An underpaid invoice topped up later is two payments here, but one invoice at BTCPay.
    recordedPayment(PaymentGateway::Btcpay, 'INV1:1000', 1000);
    recordedPayment(PaymentGateway::Btcpay, 'INV1:1599', 599);
    fakeGatewayReports([], [['id' => 'INV1', 'amount' => '15.99']]);

    $run = app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY), PaymentGateway::Btcpay)[0];

    expect($run->status)->toBe(ReconciliationStatus::Balanced)
        ->and($run->recorded_count)->toBe(1)
        ->and($run->recorded_cents)->toBe(1599);
});

it('flags a payment the gateway has but Northname never recorded, and tells staff', function () {
    fakeGatewayReports([['id' => 'CAPTURE-LOST', 'value' => '11.99']], []);

    $run = app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY), PaymentGateway::PayPal)[0];

    expect($run->status)->toBe(ReconciliationStatus::Differences)
        ->and($run->differences)->toHaveCount(1)
        ->and($run->differences[0]['problem'])->toBe('not_recorded')
        ->and($run->differences[0]['reference'])->toBe('CAPTURE-LOST')
        ->and($run->gateway_cents)->toBe(1199)
        ->and($run->recorded_cents)->toBe(0)
        ->and(AuditLog::query()->where('event', 'payments.reconciliation')->exists())->toBeTrue();

    Notification::assertSentTo($this->staff, DatabaseNotification::class);
});

it('flags an amount that does not match, and a payment the gateway does not know', function () {
    recordedPayment(PaymentGateway::PayPal, 'CAPTURE-1', 1199);
    recordedPayment(PaymentGateway::PayPal, 'CAPTURE-GHOST', 500);
    fakeGatewayReports([['id' => 'CAPTURE-1', 'value' => '10.99']], []);

    $run = app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY), PaymentGateway::PayPal)[0];
    $problems = array_column($run->differences ?? [], 'problem', 'reference');

    expect($run->status)->toBe(ReconciliationStatus::Differences)
        ->and($problems)->toBe(['CAPTURE-1' => 'amount_differs', 'CAPTURE-GHOST' => 'not_at_gateway']);
});

it('records a gateway it could not ask as failed, never as balanced', function () {
    fakeGatewayReports([], [], payPalAllowed: false);

    $run = app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY), PaymentGateway::PayPal)[0];

    expect($run->status)->toBe(ReconciliationStatus::Failed)
        ->and($run->message)->toContain('NOT_AUTHORIZED');

    Notification::assertSentTo($this->staff, DatabaseNotification::class);
});

it('ignores refunds and pending transactions on the gateway side', function () {
    fakeGatewayReports([
        ['id' => 'REFUND-1', 'value' => '-11.99'],
        ['id' => 'CAPTURE-PENDING', 'value' => '11.99', 'status' => 'P'],
    ], []);

    $run = app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY), PaymentGateway::PayPal)[0];

    expect($run->status)->toBe(ReconciliationStatus::Balanced)
        ->and($run->gateway_count)->toBe(0);
});

it('keeps one run per gateway and day, and shows them to staff', function () {
    recordedPayment(PaymentGateway::PayPal, 'CAPTURE-1', 1199);
    fakeGatewayReports([['id' => 'CAPTURE-1', 'value' => '11.99']], []);

    app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY), PaymentGateway::PayPal);
    app(Reconciliation::class)->run(CarbonImmutable::parse(RECONCILE_DAY), PaymentGateway::PayPal);

    expect(ReconciliationRun::query()->count())->toBe(1);

    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ReconciliationPage::class)->assertOk()->assertSee(RECONCILE_DAY);
});

it('runs from the command line for a chosen day', function () {
    fakeGatewayReports([['id' => 'CAPTURE-1', 'value' => '11.99']], []);

    $this->artisan('payments:reconcile', ['--date' => RECONCILE_DAY, '--gateway' => 'paypal'])
        ->assertExitCode(1);

    $this->artisan('payments:reconcile', ['--gateway' => 'nonsense'])->assertFailed();

    expect(ReconciliationRun::query()->where('gateway', PaymentGateway::PayPal->value)->sole()->status)
        ->toBe(ReconciliationStatus::Differences);
});
