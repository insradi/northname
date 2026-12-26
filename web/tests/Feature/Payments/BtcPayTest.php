<?php

use App\Checkout\Checkout;
use App\Checkout\PaymentMethods;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Filament\Resources\Payments\Pages\ViewPayment;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\GatewayEvent;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\OrderExpired;
use App\Notifications\PaymentCredited;
use App\Notifications\PaymentRefunded;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

const BTCPAY_SECRET = 'webhook-secret-for-tests';

/**
 * A stand-in for the shop's BTCPay server. $state holds the invoices and their payments; tests change them the way a
 * customer's wallet and the blockchain would.
 */
function fakeBtcPay(array &$state): void
{
    $state += ['invoices' => [], 'payments' => [], 'rate' => '50000', 'created' => 0, 'refund' => null];

    Http::fake(function (HttpRequest $request) use (&$state) {
        $path = parse_url($request->url(), PHP_URL_PATH);

        if ($request->method() === 'POST' && $path === '/api/v1/stores/STORE1/invoices') {
            $state['created']++;
            $id = 'INV'.$state['created'];
            $state['invoices'][$id] = [
                'id' => $id,
                'storeId' => 'STORE1',
                'amount' => $request['amount'],
                'currency' => $request['currency'],
                'status' => 'New',
                'additionalStatus' => 'None',
                'metadata' => $request['metadata'],
                'checkoutLink' => 'https://btcpay.test/i/'.$id,
                'expirationTime' => now()->addMinutes(15)->getTimestamp(),
            ];
            $state['payments'][$id] = [];
            $state['last_body'] = $request->data();

            return Http::response($state['invoices'][$id]);
        }

        if (preg_match('#^/api/v1/stores/STORE1/invoices/([^/]+)/payment-methods$#', $path, $m)) {
            return Http::response([[
                'paymentMethodId' => 'BTC-CHAIN',
                'rate' => $state['rate'],
                'payments' => $state['payments'][$m[1]] ?? [],
            ]]);
        }

        if (preg_match('#^/api/v1/stores/STORE1/invoices/([^/]+)/refund$#', $path, $m)) {
            $state['refund'] = $request->data();

            return Http::response(['id' => 'PULL1', 'viewLink' => 'https://btcpay.test/pull-payments/PULL1']);
        }

        if (preg_match('#^/api/v1/stores/STORE1/invoices/([^/]+)$#', $path, $m)) {
            return isset($state['invoices'][$m[1]])
                ? Http::response($state['invoices'][$m[1]])
                : Http::response(['code' => 'invoice-not-found', 'message' => 'Not found'], 404);
        }

        return Http::response(['code' => 'not-found'], 404);
    });
}

function btcpayWebhook(string $deliveryId, string $type, string $invoiceId, ?string $secret = BTCPAY_SECRET, string $store = 'STORE1')
{
    $body = json_encode(['deliveryId' => $deliveryId, 'webhookId' => 'WH1', 'type' => $type, 'timestamp' => now()->getTimestamp(), 'storeId' => $store, 'invoiceId' => $invoiceId]);

    return test()->call('POST', '/payments/webhooks/btcpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_BTCPAY_SIG' => 'sha256='.hash_hmac('sha256', $body, $secret ?? ''),
    ], $body);
}

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'btcpay_url', 'https://btcpay.test', null);
    $settings->set('payments', 'btcpay_store_id', 'STORE1', null);
    $settings->set('payments', 'btcpay_api_key', 'test-api-key', null);
    $settings->set('payments', 'btcpay_webhook_secret', BTCPAY_SECRET, null);
    // Seller details, so a paid order gets a real invoice (P35).
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', 'Testikatu 1, 00100 Helsinki', null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);

    $this->btcpay = [];
    fakeBtcPay($this->btcpay);

    $this->user = User::factory()->create();
    $this->account = Account::factory()->create();
    $this->account->users()->attach($this->user->id, ['role' => AccountRole::Owner->value]);

    $holder = Contact::factory()->for($this->account)->create(['type' => ContactType::Person, 'phone' => '+358401234567', 'country_code' => 'SE']);
    $cart = Cart::query()->create(['account_id' => $this->account->id]);
    $cart->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => Tld::query()->where('name', 'com')->sole()->id,
        'domain_name' => 'bitcoin-maksu.com',
        'years' => 1,
        'price_cents' => 1199,
        'currency' => 'EUR',
    ]);

    $this->order = app(Checkout::class)->place($this->account, $this->user, $cart, $holder, ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], PaymentGateway::Btcpay);
    $this->request = $this->order->paymentRequests()->sole();
});

it('takes a bitcoin payment through BTCPay and refunds it as a pull payment', function () {
    // Off to BTCPay: an invoice in euros for what is due.
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid))
        ->assertRedirect('https://btcpay.test/i/INV1');

    expect($this->request->fresh()->reference)->toBe('INV1')
        ->and($this->btcpay['last_body']['amount'])->toBe('11.99')
        ->and($this->btcpay['last_body']['currency'])->toBe('EUR')
        ->and($this->btcpay['last_body']['metadata']['paymentRequestId'])->toBe($this->request->uuid)
        ->and($this->btcpay['last_body']['checkout']['redirectURL'])->toBe(route('payments.btcpay.return', $this->request->uuid));

    // Clicking again reuses the open invoice.
    $this->get(route('payments.btcpay.start', $this->request->uuid))->assertRedirect('https://btcpay.test/i/INV1');
    expect($this->btcpay['created'])->toBe(1);

    // Sent but unconfirmed: nothing is recorded yet.
    $this->btcpay['invoices']['INV1']['status'] = 'Processing';
    $this->btcpay['payments']['INV1'] = [['value' => '0.0002398', 'status' => 'Processing']];
    $this->get(route('payments.btcpay.return', $this->request->uuid))
        ->assertSessionHas('status', 'Your bitcoin payment has been seen and is waiting for confirmation. We will email you when it is confirmed.');
    expect(Payment::query()->count())->toBe(0);

    // Confirmed: BTCPay settles the invoice and tells us.
    $this->btcpay['invoices']['INV1']['status'] = 'Settled';
    $this->btcpay['payments']['INV1'][0]['status'] = 'Settled';
    btcpayWebhook('D1', 'InvoiceSettled', 'INV1')->assertOk();
    btcpayWebhook('D1', 'InvoiceSettled', 'INV1')->assertOk();
    btcpayWebhook('D2', 'InvoicePaymentSettled', 'INV1')->assertOk();

    $payment = Payment::query()->sole();

    expect($payment->gateway)->toBe(PaymentGateway::Btcpay)
        ->and($payment->amount_cents)->toBe(1199)
        ->and($payment->gateway_reference)->toBe('INV1:1199')
        ->and($this->request->fresh()->status)->toBe(PaymentRequestStatus::Paid)
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and(GatewayEvent::query()->count())->toBe(2);

    $this->get(route('payments.btcpay.return', $this->request->uuid))->assertSessionHas('status', 'Thank you, your payment arrived.');

    // Staff refund it: BTCPay makes a pull payment the customer claims.
    $staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewPayment::class, ['record' => $payment->getRouteKey()])
        ->callAction('refundToPaymentMethod', data: ['amount' => '11.99', 'reason' => 'Customer asked'])
        ->assertHasNoActionErrors();

    $refund = Refund::query()->sole();

    expect($this->btcpay['refund'])->toMatchArray(['refundVariant' => 'Custom', 'customAmount' => '11.99', 'customCurrency' => 'EUR', 'paymentMethod' => 'BTC-CHAIN'])
        ->and($refund->method)->toBe(RefundMethod::OriginalMethod)
        ->and($refund->status)->toBe(RefundStatus::Pending)
        ->and($refund->gateway_reference)->toBe('PULL1')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(AuditLog::query()->where('event', 'credit_note.issued')->count())->toBe(1);

    Notification::assertSentTo($this->user, PaymentRefunded::class, fn (PaymentRefunded $n) => $n->claimUrl === 'https://btcpay.test/pull-payments/PULL1');
});

it('counts an underpaid invoice, then the rest paid to the same invoice, once each', function () {
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid));

    // €5.00 confirmed (0.0001 BTC at 50 000 €/BTC).
    $this->btcpay['invoices']['INV1']['additionalStatus'] = 'PaidPartial';
    $this->btcpay['payments']['INV1'] = [['value' => '0.0001', 'status' => 'Settled']];
    btcpayWebhook('D1', 'InvoicePaymentSettled', 'INV1')->assertOk();

    expect(Payment::query()->sole()->amount_cents)->toBe(500)
        ->and($this->request->fresh()->status)->toBe(PaymentRequestStatus::Open);

    $this->btcpay['invoices']['INV1']['status'] = 'Settled';
    $this->btcpay['invoices']['INV1']['additionalStatus'] = 'None';
    btcpayWebhook('D2', 'InvoiceSettled', 'INV1')->assertOk();

    expect(Payment::query()->orderBy('id')->pluck('amount_cents')->all())->toBe([500, 699])
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Completed);
});

it('moves an underpaid, expired invoice to credit when the order runs out of time', function () {
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid));

    $this->btcpay['invoices']['INV1']['status'] = 'Expired';
    $this->btcpay['invoices']['INV1']['additionalStatus'] = 'PaidPartial';
    $this->btcpay['payments']['INV1'] = [['value' => '0.0001', 'status' => 'Settled']];
    btcpayWebhook('D1', 'InvoiceExpired', 'INV1')->assertOk();

    $this->travel(25)->hours();
    $this->artisan('orders:expire')->assertSuccessful();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Expired)
        ->and($this->account->creditBalanceCents())->toBe(500);
    Notification::assertSentTo($this->user, OrderExpired::class, fn (OrderExpired $n) => $n->creditedCents === 500);
});

it('credits a payment that confirms after the order expired, and registers nothing', function () {
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid));
    $this->travel(25)->hours();
    $this->artisan('orders:expire')->assertSuccessful();

    $this->btcpay['invoices']['INV1']['status'] = 'Settled';
    $this->btcpay['invoices']['INV1']['additionalStatus'] = 'PaidLate';
    btcpayWebhook('D1', 'InvoiceSettled', 'INV1')->assertOk();

    expect($this->account->creditBalanceCents())->toBe(1199)
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Expired)
        ->and($this->registry->callCount('register'))->toBe(0);
    Notification::assertSentTo($this->user, PaymentCredited::class);
});

it('puts an overpayment in credit', function () {
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid));

    $this->btcpay['invoices']['INV1']['status'] = 'Settled';
    $this->btcpay['invoices']['INV1']['additionalStatus'] = 'PaidOver';
    $this->btcpay['payments']['INV1'] = [['value' => '0.00026', 'status' => 'Settled']];
    btcpayWebhook('D1', 'InvoiceSettled', 'INV1')->assertOk();

    expect(Payment::query()->sole()->amount_cents)->toBe(1300)
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($this->account->creditBalanceCents())->toBe(101);
});

it('never counts unconfirmed payments', function () {
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid));

    $this->btcpay['invoices']['INV1']['status'] = 'Expired';
    $this->btcpay['payments']['INV1'] = [['value' => '0.001', 'status' => 'Processing']];
    btcpayWebhook('D1', 'InvoiceExpired', 'INV1')->assertOk();

    expect(Payment::query()->count())->toBe(0);
});

it('refuses unsigned or wrongly signed deliveries, ignores other stores, and waits without a secret', function () {
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid));
    $this->btcpay['invoices']['INV1']['status'] = 'Settled';

    btcpayWebhook('D1', 'InvoiceSettled', 'INV1', 'wrong-secret')->assertStatus(400);
    btcpayWebhook('D2', 'InvoiceSettled', 'INV1', BTCPAY_SECRET, 'OTHER-STORE')->assertOk();

    expect(Payment::query()->count())->toBe(0)
        ->and(GatewayEvent::query()->count())->toBe(0);

    app(SettingsRepository::class)->set('payments', 'btcpay_webhook_secret', null, null);
    btcpayWebhook('D3', 'InvoiceSettled', 'INV1')->assertStatus(503);
});

it('alerts staff about an invalid invoice and records nothing', function () {
    $staff = User::factory()->staff()->create();
    $this->actingAs($this->user)->get(route('payments.btcpay.start', $this->request->uuid));

    $this->btcpay['invoices']['INV1']['status'] = 'Invalid';
    $this->btcpay['payments']['INV1'] = [['value' => '0.0002398', 'status' => 'Invalid']];
    btcpayWebhook('D1', 'InvoiceInvalid', 'INV1')->assertOk();

    expect(Payment::query()->count())->toBe(0);
    Notification::assertSentTo($staff, DatabaseNotification::class);
});

it('ignores invoices Northname did not create', function () {
    $this->btcpay['invoices']['FOREIGN'] = ['id' => 'FOREIGN', 'storeId' => 'STORE1', 'amount' => '50', 'status' => 'Settled', 'additionalStatus' => 'None', 'metadata' => []];

    btcpayWebhook('D1', 'InvoiceSettled', 'FOREIGN')->assertOk();

    expect(Payment::query()->count())->toBe(0)
        ->and(GatewayEvent::query()->sole()->outcome)->toBe('ignored');
});

it('offers bitcoin only when every BTCPay setting is filled in', function () {
    expect(app(PaymentMethods::class)->available())->toHaveKey('btcpay')
        ->and(app(PaymentMethods::class)->forTopUp())->toHaveKey('btcpay');

    app(SettingsRepository::class)->set('payments', 'btcpay_api_key', null, null);

    expect(app(PaymentMethods::class)->available())->not->toHaveKey('btcpay');
});
