<?php

use App\Billing\Contracts\RefundsFailedOrderItems;
use App\Billing\InsufficientCredit;
use App\Billing\Ledger;
use App\Checkout\Checkout;
use App\Checkout\CheckoutProblem;
use App\Checkout\PaymentMethods;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\RefundMethod;
use App\Filament\Resources\PaymentRequests\Pages\ViewPaymentRequest;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\OrderExpired;
use App\Notifications\OrderItemRefunded;
use App\Notifications\OrderPlaced;
use App\Notifications\PaymentCredited;
use App\Notifications\PaymentPartlyReceived;
use App\Notifications\PaymentReceived;
use App\Payments\PaymentSettlement;
use App\Payments\RfReference;
use App\Payments\Settlement;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'bank_account_name', 'Northname Test', null);
    $settings->set('payments', 'bank_iban', 'FI21 1234 5600 0007 85', null);
    $settings->set('payments', 'bank_bic', 'NDEAFIHH', null);
    // Seller details, so a paid order gets a real invoice (P35).
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', 'Testikatu 1, 00100 Helsinki', null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create();
    $this->account->users()->attach($this->user->id, ['role' => AccountRole::Owner->value]);
    $this->holder = Contact::factory()->for($this->account)->create([
        'type' => ContactType::Organization,
        'organization' => 'Maksu Oy',
        'registration_number' => '2834721-7',
        'phone' => '+358401234567',
        'postal_code' => '00100',
        'country_code' => 'FI',
        'registry_data' => ['fi_holder_type' => 1],
    ]);
});

/**
 * Places an order for the names (.fi 15,99 €, .com 11,99 €) and returns it.
 */
function orderFor(Account $account, User $user, Contact $holder, PaymentGateway $gateway, string ...$domains): Order
{
    $cart = Cart::query()->create(['account_id' => $account->id]);
    $prices = ['fi' => 1599, 'com' => 1199];

    foreach ($domains as $domain) {
        $ending = substr($domain, strrpos($domain, '.') + 1);
        $cart->items()->create([
            'type' => OrderItemType::Register,
            'tld_id' => Tld::query()->where('name', $ending)->sole()->id,
            'domain_name' => $domain,
            'years' => 1,
            'price_cents' => $prices[$ending],
            'currency' => 'EUR',
        ]);
    }

    return app(Checkout::class)->place($account, $user, $cart, $holder, ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi', 'start_now'], $gateway, '203.0.113.9');
}

function recordBankPayment(PaymentRequest $request, string $euros, string $bankReference): void
{
    Livewire::test(ViewPaymentRequest::class, ['record' => $request->getRouteKey()])
        ->callAction('recordBankPayment', data: [
            'amount' => $euros,
            'received_on' => now()->toDateString(),
            'bank_reference' => $bankReference,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified();
}

function actAsStaff(): User
{
    $staff = User::factory()->staff()->withAppAuthentication()->create();
    test()->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $staff;
}

it('runs bank transfer end to end: reference, part payment, the rest, registration, a failed item refunded to credit, and credit spent', function () {
    // 1. Checkout with bank transfer gives an RF reference and instructions.
    $order = orderFor($this->account, $this->user, $this->holder, PaymentGateway::BankTransfer, 'maksu.fi', 'maksu.com');
    $request = $order->paymentRequests()->sole();

    expect($request->reference)->toBe(RfReference::forNumber(100000 + $request->id))
        ->and(RfReference::isValid((string) $request->reference))->toBeTrue()
        ->and($order->total_cents)->toBe(2798);

    $this->actingAs($this->user)->get(route('account.orders.show', $order->uuid))
        ->assertOk()
        ->assertSee('FI21 1234 5600 0007 85')
        ->assertSee(RfReference::format((string) $request->reference))
        ->assertSee('NDEAFIHH');

    Notification::assertSentTo($this->user, OrderPlaced::class, function (OrderPlaced $notification) use ($request) {
        return str_contains(implode("\n", $notification->toMail($this->user)->introLines), RfReference::format((string) $request->reference));
    });

    // 2. Staff record part of the money: the order keeps waiting.
    $staff = actAsStaff();
    recordBankPayment($request, '10.00', 'ARCHIVE-0001');

    expect($request->fresh()->status)->toBe(PaymentRequestStatus::Open)
        ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and(app(PaymentSettlement::class)->remainingCents($request))->toBe(1798);
    Notification::assertSentTo($this->user, PaymentPartlyReceived::class, fn (PaymentPartlyReceived $n) => $n->remainingCents === 1798);

    // 3. The rest arrives; the registry refuses one of the two names.
    $this->registry->failNext('register', RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, 'Not available.'));
    recordBankPayment($request, '17.98', 'ARCHIVE-0002');

    $order->refresh();
    $failed = $order->items()->where('status', OrderItemStatus::Failed->value)->sole();
    $refund = Refund::query()->sole();

    expect($request->fresh()->status)->toBe(PaymentRequestStatus::Paid)
        ->and($order->paid_at)->not->toBeNull()
        ->and($order->status)->toBe(OrderStatus::PartiallyFailed)
        ->and($order->items()->where('status', OrderItemStatus::Completed->value)->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(2)
        ->and($refund->method)->toBe(RefundMethod::AccountCredit)
        ->and($refund->amount_cents)->toBe($failed->amount_cents)
        ->and($refund->order_item_id)->toBe($failed->id)
        ->and($this->account->creditBalanceCents())->toBe($failed->amount_cents)
        ->and(AuditLog::query()->where('event', 'invoice.issued')->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'payment.received')->where('user_id', $staff->id)->count())->toBe(2);

    Notification::assertSentTo($this->user, PaymentReceived::class);
    Notification::assertSentTo($this->user, OrderItemRefunded::class, fn (OrderItemRefunded $n) => $n->amountCents === $failed->amount_cents);

    // 4. The credit pays the next order at once.
    $this->actingAs($this->user);
    expect(app(PaymentMethods::class)->available($this->account, 1199))->toHaveKey('account_credit');

    $second = orderFor($this->account, $this->user, $this->holder, PaymentGateway::AccountCredit, 'saldolla.com');

    expect($second->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($second->paymentRequests()->sole()->status)->toBe(PaymentRequestStatus::Paid)
        ->and($this->account->creditBalanceCents())->toBe($failed->amount_cents - 1199)
        ->and(LedgerEntry::query()->where('account_id', $this->account->id)->orderBy('id')->get()->map(fn (LedgerEntry $entry) => $entry->type)->all())
        ->toBe([LedgerEntryType::Refund, LedgerEntryType::OrderPayment]);
});

it('counts the same bank archive ID only once', function () {
    $order = orderFor($this->account, $this->user, $this->holder, PaymentGateway::BankTransfer, 'kerran.com');
    $request = $order->paymentRequests()->sole();
    $settlement = app(PaymentSettlement::class);

    expect($settlement->receive($request, 1199, 'SAME-ID')->outcome)->toBe(Settlement::PAID)
        ->and($settlement->receive($request, 1199, 'SAME-ID')->outcome)->toBe(Settlement::DUPLICATE)
        ->and(Payment::query()->count())->toBe(1)
        ->and($this->account->creditBalanceCents())->toBe(0);
});

it('adds an overpayment to account credit', function () {
    $order = orderFor($this->account, $this->user, $this->holder, PaymentGateway::BankTransfer, 'liikaa.com');

    $settlement = app(PaymentSettlement::class)->receive($order->paymentRequests()->sole(), 2000, 'OVER-1');

    expect($settlement->outcome)->toBe(Settlement::PAID)
        ->and($settlement->creditedCents)->toBe(801)
        ->and($order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($this->account->creditBalanceCents())->toBe(801);

    Notification::assertSentTo($this->user, PaymentReceived::class, fn (PaymentReceived $n) => $n->creditedCents === 801);
});

it('credits a payment that arrives after the order expired, and registers nothing', function () {
    $order = orderFor($this->account, $this->user, $this->holder, PaymentGateway::BankTransfer, 'myohassa.com');
    $this->travel(8)->days();
    $this->artisan('orders:expire')->assertSuccessful();

    $settlement = app(PaymentSettlement::class)->receive($order->paymentRequests()->sole(), 1199, 'LATE-1');

    expect($settlement->outcome)->toBe(Settlement::CREDITED)
        ->and($order->fresh()->status)->toBe(OrderStatus::Expired)
        ->and($this->account->creditBalanceCents())->toBe(1199)
        ->and($this->registry->callCount('register'))->toBe(0);

    Notification::assertSentTo($this->user, PaymentCredited::class);
});

it('moves a part payment to credit when the order expires', function () {
    $order = orderFor($this->account, $this->user, $this->holder, PaymentGateway::BankTransfer, 'vajaa.com');
    app(PaymentSettlement::class)->receive($order->paymentRequests()->sole(), 500, 'PART-1');

    $this->travel(8)->days();
    $this->artisan('orders:expire')->assertSuccessful();

    expect($order->fresh()->status)->toBe(OrderStatus::Expired)
        ->and($this->account->creditBalanceCents())->toBe(500);

    Notification::assertSentTo($this->user, OrderExpired::class, fn (OrderExpired $n) => $n->creditedCents === 500);
});

it('offers account credit only when it covers the order, and refuses it otherwise', function () {
    app(Ledger::class)->credit($this->account, 1000, LedgerEntryType::Adjustment, 'Test credit');

    expect(app(PaymentMethods::class)->available($this->account, 1199))->not->toHaveKey('account_credit')
        ->and(app(PaymentMethods::class)->available($this->account, 999))->toHaveKey('account_credit');

    expect(fn () => orderFor($this->account, $this->user, $this->holder, PaymentGateway::AccountCredit, 'kallis.com'))
        ->toThrow(CheckoutProblem::class, 'credit does not cover');

    expect(Order::query()->count())->toBe(0)
        ->and($this->account->creditBalanceCents())->toBe(1000);
});

it('never lets the ledger go below zero', function () {
    expect(fn () => app(Ledger::class)->debit($this->account, 1, LedgerEntryType::OrderPayment, 'Too much'))
        ->toThrow(InsufficientCredit::class);

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('refunds a failed item only once, and nothing for an unpaid order', function () {
    $order = orderFor($this->account, $this->user, $this->holder, PaymentGateway::BankTransfer, 'kahdesti.com');
    $item = $order->items()->sole();
    $refunds = app(RefundsFailedOrderItems::class);

    $refunds->refundToCredit($item, 'Unpaid');
    expect(Refund::query()->count())->toBe(0);

    $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
    $refunds->refundToCredit($item, 'Registry refused');
    $refunds->refundToCredit($item, 'Registry refused again');

    expect(Refund::query()->count())->toBe(1)
        ->and($this->account->creditBalanceCents())->toBe(1199);
});

it('adds credit by bank transfer from the credit page', function () {
    $this->actingAs($this->user)->get(route('account.credit'))
        ->assertOk()
        ->assertSee('Account credit')
        ->assertSee('Add credit (€)', false);

    $this->actingAs($this->user)->post(route('account.credit.store'), ['amount' => '25,50', 'gateway' => 'bank_transfer'])
        ->assertRedirect();

    $order = Order::query()->sole();
    $request = $order->paymentRequests()->sole();

    expect($order->items()->sole()->type)->toBe(OrderItemType::CreditTopUp)
        ->and($order->total_cents)->toBe(2550)
        ->and(RfReference::isValid((string) $request->reference))->toBeTrue();

    app(PaymentSettlement::class)->receive($request, 2550, 'TOPUP-1');

    expect($order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($this->account->creditBalanceCents())->toBe(2550)
        ->and(LedgerEntry::query()->sole()->type)->toBe(LedgerEntryType::TopUp);

    $this->actingAs($this->user)->get(route('account'))->assertSee('25.50');
});

it('refuses a top-up outside the limits or with a method that can’t add credit', function () {
    $this->actingAs($this->user)->post(route('account.credit.store'), ['amount' => '5', 'gateway' => 'bank_transfer'])
        ->assertSessionHasErrors('amount');
    $this->actingAs($this->user)->post(route('account.credit.store'), ['amount' => '50', 'gateway' => 'account_credit'])
        ->assertSessionHasErrors('gateway');

    expect(Order::query()->count())->toBe(0);
});

it('shows the record action only for bank transfers, and lists requests by reference', function () {
    $order = orderFor($this->account, $this->user, $this->holder, PaymentGateway::BankTransfer, 'lista.com');
    $request = $order->paymentRequests()->sole();
    $creditRequest = PaymentRequest::query()->create([
        'account_id' => $this->account->id,
        'gateway' => PaymentGateway::AccountCredit,
        'status' => PaymentRequestStatus::Paid,
        'amount_cents' => 100,
    ]);

    actAsStaff();

    $this->get('/admin/payment-requests')->assertOk()->assertSee(RfReference::format((string) $request->reference));
    $this->get("/admin/payment-requests/{$request->id}")->assertOk();

    Livewire::test(ViewPaymentRequest::class, ['record' => $creditRequest->getRouteKey()])
        ->assertActionHidden('recordBankPayment');
});
