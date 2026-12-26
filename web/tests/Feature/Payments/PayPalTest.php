<?php

use App\Billing\Ledger;
use App\Checkout\Checkout;
use App\Checkout\PaymentMethods;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\DomainStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Enums\RegistryOperationType;
use App\Filament\Resources\Accounts\Pages\ViewAccount;
use App\Filament\Resources\Payments\Pages\ViewPayment;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\GatewayEvent;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\PaymentReceived;
use App\Notifications\PaymentRefunded;
use App\Payments\PayPal\PayPalRefunds;
use App\Registry\BackendManager;
use App\Registry\Pipeline\OperationQueue;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * A stand-in for PayPal's sandbox API. $state changes what it answers: capture status, verification, declines.
 */
function fakePayPal(array &$state): void
{
    $state += ['capture_status' => 'COMPLETED', 'verified' => true, 'decline' => false, 'captures' => 0, 'order' => null];

    Http::fake(function (HttpRequest $request) use (&$state) {
        $url = $request->url();
        $body = json_decode($request->body(), true) ?: [];

        if (str_ends_with($url, '/v1/oauth2/token')) {
            return Http::response(['access_token' => 'test-token', 'expires_in' => 32400]);
        }

        if (str_ends_with($url, '/v1/notifications/verify-webhook-signature')) {
            return Http::response(['verification_status' => $state['verified'] ? 'SUCCESS' : 'FAILURE']);
        }

        if (str_ends_with($url, '/v2/checkout/orders')) {
            $state['order'] = $body;

            return Http::response([
                'id' => 'PAYPAL-ORDER-1',
                'status' => 'PAYER_ACTION_REQUIRED',
                'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PAYPAL-ORDER-1']],
            ], 201);
        }

        if (preg_match('#/v2/checkout/orders/([^/]+)/capture$#', $url, $match)) {
            if ($state['decline']) {
                return Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'INSTRUMENT_DECLINED']], 'debug_id' => 'abc'], 422);
            }

            $state['captures']++;
            $unit = $state['order']['purchase_units'][0];

            return Http::response([
                'id' => $match[1],
                'status' => 'COMPLETED',
                'purchase_units' => [[
                    'reference_id' => $unit['reference_id'],
                    'payments' => ['captures' => [[
                        'id' => 'CAPTURE-1',
                        'status' => $state['capture_status'],
                        'amount' => $unit['amount'],
                        'custom_id' => $unit['custom_id'],
                    ]]],
                ]],
            ], 201);
        }

        if (preg_match('#/v2/payments/captures/([^/]+)/refund$#', $url)) {
            return Http::response(['id' => 'REFUND-1', 'status' => 'COMPLETED', 'amount' => $body['amount']], 201);
        }

        return Http::response(['name' => 'NOT_FOUND'], 404);
    });
}

function paypalWebhook(array $event)
{
    return test()->call('POST', '/payments/webhooks/paypal', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA',
        'HTTP_PAYPAL_CERT_URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
        'HTTP_PAYPAL_TRANSMISSION_ID' => 'tx-'.$event['id'],
        'HTTP_PAYPAL_TRANSMISSION_SIG' => 'signature',
        'HTTP_PAYPAL_TRANSMISSION_TIME' => now()->toIso8601String(),
    ], json_encode($event));
}

function captureEvent(string $id, string $type, array $resource): array
{
    return ['id' => $id, 'event_type' => $type, 'resource_type' => 'capture', 'resource' => $resource];
}

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'paypal_client_id', 'sandbox-client', null);
    $settings->set('payments', 'paypal_client_secret', 'sandbox-secret', null);
    $settings->set('payments', 'paypal_webhook_id', 'WEBHOOK-1', null);
    // Seller details, so a paid order gets a real invoice (P35).
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', 'Testikatu 1, 00100 Helsinki', null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);
    $this->paypal = [];
    fakePayPal($this->paypal);

    $this->user = User::factory()->create();
    $this->account = Account::factory()->create();
    $this->account->users()->attach($this->user->id, ['role' => AccountRole::Owner->value]);

    $holder = Contact::factory()->for($this->account)->create(['type' => ContactType::Person, 'phone' => '+358401234567', 'country_code' => 'SE']);
    $cart = Cart::query()->create(['account_id' => $this->account->id]);
    $cart->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => Tld::query()->where('name', 'com')->sole()->id,
        // Not "paypal-…": fraud screening (P47) rightly holds a name that imitates a brand, which has nothing to
        // do with what these tests are about.
        'domain_name' => 'kortti-maksu.com',
        'years' => 1,
        'price_cents' => 1199,
        'currency' => 'EUR',
    ]);

    $this->order = app(Checkout::class)->place($this->account, $this->user, $cart, $holder, ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], PaymentGateway::PayPal);
    $this->request = $this->order->paymentRequests()->sole();
});

function staffInAdmin(): User
{
    $staff = User::factory()->staff()->withAppAuthentication()->create();
    test()->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $staff;
}

it('takes a PayPal payment and refunds it: order, payment, refund, credit note and emails', function () {
    // Off to PayPal.
    $this->actingAs($this->user)->get(route('payments.paypal.start', $this->request->uuid))
        ->assertRedirect('https://www.sandbox.paypal.com/checkoutnow?token=PAYPAL-ORDER-1');

    $unit = $this->paypal['order']['purchase_units'][0];

    expect($this->request->fresh()->reference)->toBe('PAYPAL-ORDER-1')
        ->and($unit['amount'])->toBe(['currency_code' => 'EUR', 'value' => '11.99'])
        ->and($unit['custom_id'])->toBe($this->request->uuid)
        ->and($this->paypal['order']['payment_source']['paypal']['experience_context']['return_url'])->toBe(route('payments.paypal.return'));

    // Back from PayPal: captured, paid, registered.
    $this->get(route('payments.paypal.return', ['token' => 'PAYPAL-ORDER-1', 'PayerID' => 'PAYER']))
        ->assertRedirect(route('account.orders.show', $this->order->uuid))
        ->assertSessionHas('status', 'Thank you, your payment arrived.');

    $payment = Payment::query()->sole();

    expect($payment->gateway)->toBe(PaymentGateway::PayPal)
        ->and($payment->gateway_reference)->toBe('CAPTURE-1')
        ->and($payment->amount_cents)->toBe(1199)
        ->and($this->request->fresh()->status)->toBe(PaymentRequestStatus::Paid)
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and(AuditLog::query()->where('event', 'invoice.issued')->count())->toBe(1);
    Notification::assertSentTo($this->user, PaymentReceived::class);

    // The webhook for the same capture changes nothing.
    paypalWebhook(captureEvent('WH-1', 'PAYMENT.CAPTURE.COMPLETED', ['id' => 'CAPTURE-1', 'status' => 'COMPLETED', 'custom_id' => $this->request->uuid, 'amount' => ['currency_code' => 'EUR', 'value' => '11.99']]))
        ->assertOk();
    expect(Payment::query()->count())->toBe(1);

    // Staff refund it in full.
    $staff = staffInAdmin();
    Livewire::test(ViewPayment::class, ['record' => $payment->getRouteKey()])
        ->callAction('refundToPaymentMethod', data: ['amount' => '11.99', 'reason' => 'Customer asked'])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $refund = Refund::query()->sole();

    expect($refund->method)->toBe(RefundMethod::OriginalMethod)
        ->and($refund->status)->toBe(RefundStatus::Completed)
        ->and($refund->gateway_reference)->toBe('REFUND-1')
        ->and($refund->amount_cents)->toBe(1199)
        ->and($refund->created_by)->toBe($staff->id)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($this->account->creditBalanceCents())->toBe(0)
        ->and(AuditLog::query()->where('event', 'credit_note.issued')->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'payment.refunded')->where('user_id', $staff->id)->count())->toBe(1);
    Notification::assertSentTo($this->user, PaymentRefunded::class);

    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/v2/payments/captures/CAPTURE-1/refund')
        && $request->hasHeader('PayPal-Request-Id')
        && $request['amount'] === ['currency_code' => 'EUR', 'value' => '11.99']);
});

it('waits for the webhook when PayPal holds the capture as pending', function () {
    $this->paypal['capture_status'] = 'PENDING';
    $this->actingAs($this->user)->get(route('payments.paypal.start', $this->request->uuid));

    $this->get(route('payments.paypal.return', ['token' => 'PAYPAL-ORDER-1']))
        ->assertSessionHas('status', 'PayPal is still processing your payment. We will email you when it arrives.');
    expect(Payment::query()->count())->toBe(0);

    paypalWebhook(captureEvent('WH-2', 'PAYMENT.CAPTURE.COMPLETED', ['id' => 'CAPTURE-1', 'status' => 'COMPLETED', 'custom_id' => $this->request->uuid, 'amount' => ['currency_code' => 'EUR', 'value' => '11.99']]))
        ->assertOk();

    expect(Payment::query()->sole()->gateway_reference)->toBe('CAPTURE-1')
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Completed);
});

it('keeps the order waiting when PayPal declines the payment method', function () {
    $this->paypal['decline'] = true;
    $this->actingAs($this->user)->get(route('payments.paypal.start', $this->request->uuid));

    $this->get(route('payments.paypal.return', ['token' => 'PAYPAL-ORDER-1']))
        ->assertSessionHas('status', 'PayPal declined the payment method. Please try again with another one.');

    expect($this->request->fresh()->status)->toBe(PaymentRequestStatus::Open)
        ->and(Payment::query()->count())->toBe(0);
});

it('sends the customer back to the order when they cancel at PayPal', function () {
    $this->get(route('payments.paypal.cancel', $this->request->uuid))
        ->assertRedirect(route('account.orders.show', $this->order->uuid))
        ->assertSessionHas('status', 'The PayPal payment was cancelled. Nothing was charged; you can try again.');
});

it('does not start a payment for somebody else’s order, or for a closed one', function () {
    $this->actingAs(User::factory()->create())->get(route('payments.paypal.start', $this->request->uuid))->assertNotFound();

    $this->request->update(['status' => PaymentRequestStatus::Expired]);
    $this->actingAs($this->user)->get(route('payments.paypal.start', $this->request->uuid))
        ->assertSessionHas('status', 'This order is no longer waiting for payment.');
    expect($this->paypal['order'])->toBeNull();
});

it('refuses a webhook PayPal does not vouch for, and waits while no webhook ID is set', function () {
    $this->paypal['verified'] = false;
    $event = captureEvent('WH-3', 'PAYMENT.CAPTURE.COMPLETED', ['id' => 'CAPTURE-9', 'status' => 'COMPLETED', 'custom_id' => $this->request->uuid, 'amount' => ['currency_code' => 'EUR', 'value' => '11.99']]);

    paypalWebhook($event)->assertStatus(400);
    expect(Payment::query()->count())->toBe(0)->and(GatewayEvent::query()->count())->toBe(0);

    app(SettingsRepository::class)->set('payments', 'paypal_webhook_id', null, null);
    paypalWebhook($event)->assertStatus(503);
});

it('records a refund made in PayPal’s dashboard, once per event', function () {
    $this->actingAs($this->user)->get(route('payments.paypal.start', $this->request->uuid));
    $this->get(route('payments.paypal.return', ['token' => 'PAYPAL-ORDER-1']));

    $event = ['id' => 'WH-4', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => [
        'id' => 'REFUND-DASH',
        'status' => 'COMPLETED',
        'amount' => ['currency_code' => 'EUR', 'value' => '5.00'],
        'links' => [['rel' => 'up', 'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/CAPTURE-1']],
    ]];

    paypalWebhook($event)->assertOk();
    paypalWebhook($event)->assertOk();

    expect(Refund::query()->sole()->amount_cents)->toBe(500)
        ->and(Payment::query()->sole()->status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(GatewayEvent::query()->sole()->outcome)->toBe('processed');
});

it('freezes the account on a chargeback: domains locked, no transfer key, until staff lift it', function () {
    $this->actingAs($this->user)->get(route('payments.paypal.start', $this->request->uuid));
    $this->get(route('payments.paypal.return', ['token' => 'PAYPAL-ORDER-1']));

    $other = Domain::factory()->for($this->account)->create(['name' => 'vanha.com', 'unicode_name' => 'vanha.com', 'status' => DomainStatus::Active, 'transfer_lock' => false, 'tld_id' => Tld::query()->where('name', 'com')->sole()->id]);

    paypalWebhook(['id' => 'WH-5', 'event_type' => 'PAYMENT.CAPTURE.REVERSED', 'resource' => [
        'id' => 'REVERSAL-1',
        'status' => 'COMPLETED',
        'amount' => ['currency_code' => 'EUR', 'value' => '11.99'],
        'status_details' => ['reason' => 'BUYER_COMPLAINT'],
        'links' => [['rel' => 'up', 'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/CAPTURE-1']],
    ]])->assertOk();

    $account = $this->account->fresh();

    expect(Payment::query()->sole()->status)->toBe(PaymentStatus::Reversed)
        ->and($account->isFrozen())->toBeTrue()
        ->and($account->frozen_reason)->toContain('CAPTURE-1')
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::SetLock->value)->where('domain_id', $other->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'account.frozen')->count())->toBe(1);

    expect(fn () => app(OperationQueue::class)->queue($other->tld->backend, RegistryOperationType::AuthCode, ['domain' => 'vanha.com'], $other))
        ->toThrow(LogicException::class, 'frozen');

    staffInAdmin();
    $this->get('/admin/accounts')->assertOk();
    Livewire::test(ViewAccount::class, ['record' => $account->getRouteKey()])
        ->callAction('lift', data: ['note' => 'Dispute won'])
        ->assertHasNoActionErrors();

    expect($account->fresh()->isFrozen())->toBeFalse();
});

it('offers PayPal only with its client ID and secret, and for top-ups too', function () {
    expect(app(PaymentMethods::class)->available())->toHaveKey('paypal')
        ->and(app(PaymentMethods::class)->forTopUp())->toHaveKey('paypal');

    app(SettingsRepository::class)->set('payments', 'paypal_client_secret', null, null);

    expect(app(PaymentMethods::class)->available())->not->toHaveKey('paypal');
});

it('shows the PayPal link on the order page', function () {
    $this->actingAs($this->user)->get(route('account.orders.show', $this->order->uuid))
        ->assertOk()
        ->assertSee(route('payments.paypal.start', $this->request->uuid), false);
});

it('takes the credit back when a PayPal top-up is refunded, and refuses once it is spent', function () {
    $this->actingAs($this->user)->post(route('account.credit.store'), ['amount' => '20', 'gateway' => 'paypal'])->assertRedirect();
    $topUp = PaymentRequest::query()->where('amount_cents', 2000)->sole();

    $this->get(route('payments.paypal.start', $topUp->uuid));
    $this->get(route('payments.paypal.return', ['token' => 'PAYPAL-ORDER-1']));

    $payment = Payment::query()->where('payment_request_id', $topUp->id)->sole();
    expect($this->account->creditBalanceCents())->toBe(2000);

    $staff = User::factory()->staff()->create();

    app(PayPalRefunds::class)->refund($payment, 500, 'Part of it', $staff);
    expect($this->account->creditBalanceCents())->toBe(1500)
        ->and(LedgerEntry::query()->latest('id')->first()->type)->toBe(LedgerEntryType::Withdrawal)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PartiallyRefunded);

    // Spent credit can't be paid back.
    app(Ledger::class)->debit($this->account, 1500, LedgerEntryType::OrderPayment, 'Spent on a domain');
    expect(fn () => app(PayPalRefunds::class)->refund($payment, 500, 'Again', $staff))->toThrow(LogicException::class, 'already spent');
});
