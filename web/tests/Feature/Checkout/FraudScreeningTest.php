<?php

use App\Checkout\Fraud\IpCountries;
use App\Checkout\FraudScreening;
use App\Checkout\OrderReview;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\RefundMethod;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentRequest;
use App\Models\PromoCode;
use App\Models\Refund;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\OrderRejected;
use App\Payments\PaymentSettlement;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P47: every order is scored, and one that looks wrong is paid and invoiced like any other but **registers
 * nothing** until a person has looked at it. Screening never refuses an order by itself and never calls anybody
 * about a customer.
 */

beforeEach(function () {
    Notification::fake();
    $this->registry = app(BackendManager::class)->fake();

    $settings = app(SettingsRepository::class);
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', 'Testikatu 1, 00100 Helsinki', null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);
    $settings->set('billing', 'fraud_brand_names', "paypal\nnordea\nmicrosoft", null);

    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
});

/**
 * An order waiting for payment, with a holder and one domain.
 *
 * @param  array<string, mixed>  $attributes
 */
function screenableOrder(array $attributes = [], string $domain = 'esimerkki.fi', ?string $contactEmail = null, string $country = 'FI'): Order
{
    $user = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($user->id, ['role' => 'owner']);

    $contact = Contact::factory()->for($account)->create([
        'country_code' => $country,
        'city' => 'Helsinki',
        'email' => $contactEmail ?? 'asiakas@example.com',
        'phone' => '+358401234567',
    ]);

    $tld = Tld::query()->where('name', 'fi')->first() ?? Tld::factory()->fi()->create();

    $order = Order::factory()->for($account)->create(array_merge([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'status' => OrderStatus::PendingPayment,
        'subtotal_cents' => 1599,
        'total_cents' => 1599,
        'paid_at' => null,
    ], $attributes));

    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => $domain,
        'years' => 1,
        'amount_cents' => $order->total_cents,
        'status' => OrderItemStatus::Pending,
    ]);

    return $order->refresh();
}

it('clears an ordinary order and records that nothing stood out', function () {
    $order = screenableOrder();

    $assessment = app(FraudScreening::class)->screen($order, '81.175.1.1');

    expect($assessment->score)->toBe(0)
        ->and($assessment->needsReview())->toBeFalse()
        ->and($order->fresh()->risk_status)->toBe(OrderRiskStatus::Cleared)
        ->and($order->fresh()->risk_signals)->toBe([]);
});

it('notices a code for each customer that the same holder uses again from another account', function () {
    $code = PromoCode::factory()->create(['code' => 'ONCE', 'most_uses_each' => 1]);
    $free = PromoCode::factory()->create(['code' => 'OFTEN']);
    $with = function (PromoCode $used, string $domain, string $email, ?string $ip, string $phone = '+358401234567'): array {
        $order = screenableOrder(['risk_ip' => $ip], $domain, $email);
        $order->contact()->firstOrFail()->update(['phone' => $phone]);
        $order->items()->sole()->discounts()->create(['promo_code_id' => $used->id, 'code' => $used->code, 'amount_cents' => 320, 'is_kept' => false]);

        return array_values(array_filter(app(FraudScreening::class)->screen($order->refresh(), $ip)->toArray(), fn (array $signal): bool => $signal['key'] === 'promo_code_reused'));
    };

    expect($with($code, 'yksi.fi', 'eka@example.com', '81.175.1.1'))->toBe([])
        // Somebody else altogether.
        ->and($with($code, 'kaksi.fi', 'toka@example.com', '81.175.2.2', '+358409999999'))->toBe([])
        ->and($with($code, 'kolme.fi', 'eka@example.com', '81.175.3.3', '+358408888888')[0]['detail'] ?? null)->toBe('ONCE, meant for 1 domain(s) of each customer, was also used by 1 other account(s) with the same holder or from the same address.')
        ->and($with($code, 'nelja.fi', 'neljas@example.com', '81.175.4.4'))->toHaveCount(1)
        ->and($with($code, 'viisi.fi', 'viides@example.com', '81.175.2.2', '+358407777777'))->toHaveCount(1)
        // One that everybody may use as often as they like says nothing.
        ->and($with($free, 'kuusi.fi', 'eka@example.com', '81.175.1.1'))->toBe([])
        ->and($with($free, 'seitseman.fi', 'eka@example.com', '81.175.1.1'))->toBe([]);
});

it('scores a throwaway mailbox, keeping what it saw as evidence', function () {
    $order = screenableOrder(contactEmail: 'nobody@inbox.mailinator.com');

    $assessment = app(FraudScreening::class)->screen($order);
    $keys = array_column($assessment->toArray(), 'key');

    expect($keys)->toContain('disposable_email')
        ->and($assessment->toArray()[0]['detail'])->toContain('mailinator.com')
        ->and($assessment->score)->toBeGreaterThan(0);
});

it('scores a big first order, but not the second one', function () {
    app(SettingsRepository::class)->set('billing', 'fraud_first_order_eur', 100, null);

    $first = screenableOrder(['total_cents' => 25000]);
    expect(array_column(app(FraudScreening::class)->screen($first)->toArray(), 'key'))->toContain('large_first_order');

    // Once the account has paid for something, its size is no longer remarkable.
    $first->update(['paid_at' => now()]);
    $second = Order::factory()->for($first->account()->first())->create([
        'contact_id' => $first->contact_id,
        'status' => OrderStatus::PendingPayment,
        'total_cents' => 25000,
    ]);

    expect(array_column(app(FraudScreening::class)->screen($second)->toArray(), 'key'))->not->toContain('large_first_order');
});

it('scores a name that imitates a brand, including with digits for letters', function () {
    $screening = app(FraudScreening::class);

    $exact = screenableOrder(domain: 'paypal-login.fi');
    $disguised = screenableOrder(domain: 'p4yp4l.fi');
    $typo = screenableOrder(domain: 'nordeaa.fi');
    $innocent = screenableOrder(domain: 'kukkakauppa.fi');

    expect(array_column($screening->screen($exact)->toArray(), 'key'))->toContain('brand_lookalike')
        ->and(array_column($screening->screen($disguised)->toArray(), 'key'))->toContain('brand_lookalike')
        ->and(array_column($screening->screen($typo)->toArray(), 'key'))->toContain('brand_lookalike')
        ->and(array_column($screening->screen($innocent)->toArray(), 'key'))->not->toContain('brand_lookalike');
});

it('scores a holder whose country does not match where the order came from', function () {
    // The country database lives here; nothing is asked of anybody else.
    DB::table('ip_country_ranges')->insert([
        'start_ip' => IpCountries::pack('203.0.113.0'),
        'end_ip' => IpCountries::pack('203.0.113.255'),
        'country_code' => 'BR',
    ]);

    $order = screenableOrder(country: 'FI');
    $signals = array_column(app(FraudScreening::class)->screen($order, '203.0.113.9')->toArray(), 'detail', 'key');

    expect($signals)->toHaveKey('country_mismatch')
        ->and($signals['country_mismatch'])->toContain('FI')
        ->and($signals['country_mismatch'])->toContain('BR');

    // An address the database does not know is simply not a signal, rather than a guess.
    $other = screenableOrder(country: 'FI');
    expect(array_column(app(FraudScreening::class)->screen($other, '198.51.100.7')->toArray(), 'key'))->not->toContain('country_mismatch');
});

it('imports the country ranges from a CSV, and replaces them wholesale', function () {
    $path = storage_path('app/test-ip-countries.csv');
    file_put_contents($path, "203.0.113.0,203.0.113.255,br\n2001:db8::,2001:db8::ffff,DE\n10.0.0.0,10.255.255.255,ZZ\nnot,an,address\n");

    $this->artisan('geoip:import', ['file' => $path])
        ->expectsOutputToContain('3 range(s) imported, 1 line(s) skipped')
        ->assertSuccessful();

    $countries = app(IpCountries::class);

    expect($countries->forIp('203.0.113.9'))->toBe('BR')
        ->and($countries->forIp('2001:db8::5'))->toBe('DE')
        ->and($countries->forIp('198.51.100.1'))->toBeNull()
        ->and($countries->forIp('nonsense'))->toBeNull()
        // The database says ZZ for private and reserved ranges: that is "unknown", not a country, or every order
        // from behind a proxy would look like a mismatch.
        ->and($countries->forIp('10.0.0.1'))->toBeNull();

    unlink($path);
});

it('scores the same holder details turning up on unrelated accounts', function () {
    $first = screenableOrder(contactEmail: 'sama@example.com');
    $first->contact()->first()?->update(['phone' => '+358401111111']);

    $second = screenableOrder(contactEmail: 'sama@example.com');

    expect(array_column(app(FraudScreening::class)->screen($second)->toArray(), 'key'))->toContain('holder_reused');
});

it('does nothing at all while screening is switched off', function () {
    app(SettingsRepository::class)->set('billing', 'fraud_screening_enabled', false, null);

    $order = screenableOrder(domain: 'paypal-login.fi', contactEmail: 'nobody@mailinator.com');
    $assessment = app(FraudScreening::class)->screen($order);

    expect($assessment->status)->toBe(OrderRiskStatus::NotScreened)
        ->and($assessment->score)->toBe(0)
        ->and($order->fresh()->risk_status)->toBe(OrderRiskStatus::NotScreened);
});

/**
 * Pays an order the way any gateway would, so the hold is tested through the real settlement path.
 */
function payOrder(Order $order): void
{
    $request = PaymentRequest::query()->create([
        'account_id' => $order->account_id,
        'order_id' => $order->id,
        'gateway' => PaymentGateway::BankTransfer,
        'status' => PaymentRequestStatus::Open,
        'amount_cents' => $order->total_cents,
    ]);

    app(PaymentSettlement::class)->receive($request, $order->total_cents, 'ARCHIVE-'.$order->id);
}

it('takes the money and issues the invoice, but registers nothing, while an order is being checked', function () {
    $order = screenableOrder(domain: 'paypal-verify.fi');
    app(FraudScreening::class)->screen($order);

    expect($order->fresh()->risk_status)->toBe(OrderRiskStatus::Review);

    payOrder($order);
    $order->refresh();

    // Paid and invoiced like any other order...
    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->invoices()->exists())->toBeTrue()
        // ...but nothing has been handed to a registry.
        ->and($order->items()->value('status'))->toBe(OrderItemStatus::Pending)
        ->and($this->registry->callCount('register'))->toBe(0)
        ->and(AuditLog::query()->where('event', 'order.held_for_review')->exists())->toBeTrue();

    Notification::assertSentTo($this->staff, DatabaseNotification::class);
});

it('registers the order once staff approve it', function () {
    $order = screenableOrder(domain: 'paypal-verify.fi');
    app(FraudScreening::class)->screen($order);
    payOrder($order);

    app(OrderReview::class)->approve($order, $this->staff, 'Known customer, checked by phone');
    $order->refresh();

    expect($order->risk_status)->toBe(OrderRiskStatus::Approved)
        ->and($order->reviewed_by)->toBe($this->staff->id)
        ->and($order->review_note)->toBe('Known customer, checked by phone')
        // The registry answers at once in tests, so the order runs all the way through.
        ->and($order->status)->toBe(OrderStatus::Completed)
        ->and($order->items()->value('status'))->toBe(OrderItemStatus::Completed)
        ->and(AuditLog::query()->where('event', 'order.review_approved')->exists())->toBeTrue();
});

it('cancels the order and gives the money back when staff reject it', function () {
    $order = screenableOrder(domain: 'paypal-verify.fi');
    app(FraudScreening::class)->screen($order);
    payOrder($order);

    $user = $order->user()->first();
    app(OrderReview::class)->reject($order, $this->staff, 'Phishing name', toOriginalMethod: false);
    $order->refresh();

    expect($order->risk_status)->toBe(OrderRiskStatus::Rejected)
        ->and($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->items()->value('status'))->toBe(OrderItemStatus::Cancelled)
        // A refused customer is never left out of pocket.
        ->and($order->account()->first()?->creditBalanceCents())->toBe(1599)
        ->and(Refund::query()->sole()->method)->toBe(RefundMethod::AccountCredit)
        ->and(AuditLog::query()->where('event', 'order.review_rejected')->exists())->toBeTrue();

    Notification::assertSentTo($user, OrderRejected::class);
});

it('lets only one person decide, and only while the order is waiting', function () {
    $order = screenableOrder(domain: 'paypal-verify.fi');
    app(FraudScreening::class)->screen($order);
    payOrder($order);

    app(OrderReview::class)->approve($order, $this->staff);

    expect(fn () => app(OrderReview::class)->reject($order->fresh(), $this->staff, 'Too late'))
        ->toThrow(LogicException::class);
});

it('shows staff the evidence and the two decisions in the admin', function () {
    $order = screenableOrder(domain: 'paypal-verify.fi');
    app(FraudScreening::class)->screen($order);
    payOrder($order);

    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->assertOk()
        ->assertSee('brand_lookalike')
        ->assertActionVisible('approveOrder')
        ->assertActionVisible('rejectOrder')
        ->callAction('approveOrder', ['note' => 'Fine']);

    expect($order->fresh()->risk_status)->toBe(OrderRiskStatus::Approved);
});

it('tells the customer their order is being checked, and nothing more', function () {
    $order = screenableOrder(domain: 'paypal-verify.fi');
    app(FraudScreening::class)->screen($order);
    payOrder($order);

    $this->actingAs($order->user()->first())
        ->get(route('account.orders.show', $order->uuid))
        ->assertOk()
        ->assertSee('We are checking this order')
        // The reasons are never shown: they would be a recipe for getting round the checks.
        ->assertDontSee('brand_lookalike')
        ->assertDontSee('paypal-verify.fi looks like');
});
