<?php

use App\Billing\Ledger;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use App\Enums\PriceAction;
use App\Enums\RoundingMode;
use App\Models\Account;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PriceRule;
use App\Models\PromoCode;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * P74: registering, renewing and moving domains here through the customer API, paid from credit. The orders are the shop's own
 * (Checkout, DomainRenewals), so what is tested here is what the API adds: prices and agreements said in the call, and that
 * nothing happens when something is wrong.
 */

const API_TERMS = ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi', 'ax_regulation', 'start_now'];

beforeEach(function () {
    Notification::fake();
    apiWorld();
});

/**
 * An order through the API with a key of its own, the test company as the holder and everything accepted.
 *
 * @param  array<string, mixed>  $body
 */
function apiOrder(string $kind, array $body, ?string $key = null, ?string $token = null): TestResponse
{
    $body += ['accept' => API_TERMS] + ($kind === 'renew' ? [] : ['contact_id' => test()->holder->id]);

    return callApi('POST', "/orders/{$kind}", $body, ['Idempotency-Key' => $key ?? uniqid('key-', true)], $token);
}

/**
 * Nothing came of it: no order, no money gone, and no cart left lying about.
 */
function expectNoOrder(): void
{
    expect(Order::query()->exists())->toBeFalse()
        ->and(test()->account->creditBalanceCents())->toBe(10000)
        ->and(Cart::query()->exists())->toBeFalse()
        ->and(CartItem::query()->exists())->toBeFalse();
}

it('takes no order for a new domain while the shop takes none, and goes on renewing (P56)', function () {
    app(SettingsRepository::class)->set('billing', 'new_orders', false, null);

    expect(apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199])->assertConflict()->json('error.code'))->toBe('orders_closed');
    expectNoOrder();
    apiOrder('renew', ['domains' => ['oma-nimi.com'], 'total_cents' => 1199])->assertCreated();
});

it('checks names, with what they cost, in the order they were asked for', function () {
    $this->registry->taken('varattu.com');
    $names = 'varattu.com,Uusi.com,hyvä.com,oma nimi.com,jotain.zz,uusi.fi';

    expect(callApi('GET', '/availability?domains='.rawurlencode($names))->json('data'))->toBe([
        ['domain' => 'varattu.com', 'status' => 'taken', 'register_cents' => null, 'renew_cents' => null, 'currency' => 'EUR'],
        ['domain' => 'uusi.com', 'status' => 'available', 'register_cents' => 1199, 'renew_cents' => 1199, 'currency' => 'EUR'],
        // .com here takes no letters but a to z, and nobody sells .zz.
        ['domain' => 'hyvä.com', 'status' => 'not_sold', 'register_cents' => null, 'renew_cents' => null, 'currency' => 'EUR'],
        ['domain' => 'oma nimi.com', 'status' => 'not_sold', 'register_cents' => null, 'renew_cents' => null, 'currency' => 'EUR'],
        ['domain' => 'jotain.zz', 'status' => 'not_sold', 'register_cents' => null, 'renew_cents' => null, 'currency' => 'EUR'],
        ['domain' => 'uusi.fi', 'status' => 'available', 'register_cents' => 1599, 'renew_cents' => 1599, 'currency' => 'EUR'],
    ]);

    $many = implode(',', array_map(fn (int $number): string => "nimi{$number}.com", range(1, 13)));
    expect(callApi('GET', "/availability?domains={$many}")->assertUnprocessable()->json('error.fields.domains'))->toBe(['Ask for at most 12 names at a time.']);

    $this->registry->failNext('check', RegistryError::retryable('timeout', 'No answer.'));
    expect(callApi('GET', '/availability?domains=toinen.com')->json('data.0.status'))->toBe('unknown');
});

it('sells no new name under an ending that has none any more, and says what keeping one costs (P73)', function () {
    $this->domain->tld->update(['new_registrations' => false]);

    expect(callApi('GET', '/availability?domains=uusi.com')->json('data.0'))->toMatchArray(['status' => 'not_sold', 'register_cents' => null])
        ->and(callApi('GET', '/endings/com')->json('data'))->toMatchArray(['register' => [], 'renew' => [['years' => 1, 'price_cents' => 1199]]])
        ->and(apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199])->assertConflict()->json('error.code'))->toBe('not_for_sale');
    expectNoOrder();
    apiOrder('renew', ['domains' => ['oma-nimi.com'], 'total_cents' => 1199])->assertCreated();
});

it('says what endings cost and what an order has to accept', function () {
    $this->domain->tld->update(['supports_privacy' => true, 'redemption_period_days' => 30]);
    TldCost::factory()->for($this->domain->tld)->create(['action' => PriceAction::Register, 'years' => 2, 'cost_cents' => 1800]);

    expect(callApi('GET', '/endings')->json('data.*.name'))->toBe(['ax', 'com', 'fi'])
        ->and(callApi('GET', '/endings/.COM')->json('data'))->toBe([
            'name' => 'com', 'register' => [['years' => 1, 'price_cents' => 1199], ['years' => 2, 'price_cents' => 2299]], 'renew' => [['years' => 1, 'price_cents' => 1199]],
            'transfer_cents' => null, 'transfer_years' => null, 'restore_cents' => null, 'currency' => 'EUR', 'dnssec' => true, 'holder_privacy' => true, 'most_nameservers' => 13, 'other_characters' => null,
        ])
        ->and(callApi('GET', '/endings/fi')->json('data.other_characters'))->toContain('ä');
    callApi('GET', '/endings/zz')->assertNotFound();

    expect(callApi('GET', '/agreements')->json('data.*.key'))->toBe(['our_terms', 'start_now'])
        ->and(callApi('GET', '/agreements?endings=fi,.com')->json('data.*.key'))->toBe(['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi', 'start_now'])
        ->and(callApi('GET', '/agreements')->json('data.0.url'))->toBe(route('legal.terms', ['locale' => 'en']));
    callApi('GET', '/agreements?endings=zz')->assertUnprocessable();
});

it('registers domains from credit, with an invoice like any other order', function () {
    $order = apiOrder('register', ['domains' => [['name' => 'uusi.com'], ['name' => 'Toinen.com', 'years' => 1]], 'total_cents' => 2398])->assertCreated()->json('data');

    expect($order)->toMatchArray(['status' => 'completed', 'being_checked' => false, 'total_cents' => 2398, 'contact_id' => $this->holder->id])
        ->and($order['items'])->toBe([
            ['type' => 'register', 'domain' => 'uusi.com', 'years' => 1, 'price_cents' => 1199, 'discount_cents' => 0, 'promo_codes' => [], 'status' => 'completed'],
            ['type' => 'register', 'domain' => 'toinen.com', 'years' => 1, 'price_cents' => 1199, 'discount_cents' => 0, 'promo_codes' => [], 'status' => 'completed'],
        ])
        ->and($this->account->creditBalanceCents())->toBe(10000 - 2398)
        ->and($this->registry->has('uusi.com'))->toBeTrue()
        ->and(Cart::query()->exists())->toBeFalse()
        ->and(callApi('GET', "/orders/{$order['id']}")->json('data'))->toBe($order);

    $placed = Order::query()->sole();
    expect($placed->user_id)->toBe($this->user->id)
        ->and($placed->risk_ip)->toBe('127.0.0.1')
        ->and($placed->agreements()->orderBy('id')->pluck('key')->all())->toBe(['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'])
        ->and(Domain::query()->where('name', 'uusi.com')->sole()->contacts()->firstOrFail()->id)->toBe($this->holder->id);
    Notification::assertSentTo($this->user, OrderPlaced::class);

    $invoice = callApi('GET', '/invoices')->json('data.0');
    expect($invoice)->toMatchArray(['status' => 'issued', 'total_cents' => 2398, 'vat_cents' => 0, 'order_id' => $order['id']])
        ->and($invoice['lines'])->toHaveCount(2)
        ->and($invoice['pdf_url'])->toBe(url("/api/v1/invoices/{$invoice['number']}/pdf"))
        ->and(callApi('GET', "/invoices/{$invoice['number']}/pdf")->assertHeader('Content-Type', 'application/pdf')->getContent())->toStartWith('%PDF')
        ->and(callApi('GET', '/credit')->json('data'))->toBe(['balance_cents' => 7602, 'currency' => 'EUR'])
        ->and(callApi('GET', '/credit/entries')->json('data.0'))->toMatchArray(['type' => 'order_payment', 'amount_cents' => -2398, 'balance_cents' => 7602, 'order_id' => $order['id']]);
});

it('takes promo codes, and orders nothing with one that takes nothing off', function () {
    PromoCode::factory()->create(['code' => 'SPRING', 'most_uses_each' => 1]);
    PromoCode::factory()->create(['code' => 'RENEWALS', 'actions' => ['renew'], 'percent_bp' => 1000]);
    $order = fn (array $codes, int $total) => apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'promo_codes' => $codes, 'total_cents' => $total]);

    expect($order(['typo'], 1199)->assertUnprocessable()->json('error'))->toMatchArray(['code' => 'promo_code_not_valid', 'message' => 'We don’t know the code TYPO. Look at how it is written.'])
        ->and($order(['spring', 'RENEWALS'], 959)->assertUnprocessable()->json('error.message'))->toBe('It isn’t used, because it is for something else: renewals.')
        ->and($order(['spring'], 1199)->assertConflict()->json('error'))->toMatchArray(['code' => 'price_changed']);
    apiOrder('renew', ['domains' => ['oma-nimi.com'], 'promo_codes' => ['SPRING'], 'total_cents' => 1199])->assertUnprocessable();
    expectNoOrder();

    $placed = $order(['spring'], 959)->assertCreated()->json('data');
    expect($placed)->toMatchArray(['total_cents' => 959, 'discount_cents' => 240])
        ->and($placed['items'][0])->toMatchArray(['price_cents' => 959, 'discount_cents' => 240, 'promo_codes' => ['SPRING']])
        ->and($this->account->creditBalanceCents())->toBe(10000 - 959)
        // Each customer may use it for one domain.
        ->and(apiOrder('register', ['domains' => [['name' => 'toinen.com']], 'promo_codes' => ['spring'], 'total_cents' => 959])->assertUnprocessable()->json('error.message'))
        ->toBe('You have used the code SPRING already. It is good for 1 domain.');

    expect(apiOrder('renew', ['domains' => ['oma-nimi.com'], 'promo_codes' => ['renewals'], 'total_cents' => 1079])->assertCreated()->json('data.items.0'))
        ->toMatchArray(['type' => 'renew', 'price_cents' => 1079, 'discount_cents' => 120, 'promo_codes' => ['RENEWALS']]);
});

it('leaves a customer’s own cart alone', function () {
    $cart = Cart::create(['account_id' => $this->account->id]);
    $cart->items()->create(['type' => 'register', 'tld_id' => $this->domain->tld_id, 'domain_name' => 'korissa.com', 'years' => 1, 'price_cents' => 1199, 'currency' => 'EUR']);

    apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199])->assertCreated();

    expect(Cart::query()->sole()->id)->toBe($cart->id)
        ->and($cart->items()->sole()->domain_name)->toBe('korissa.com');
});

it('buys once, however often the same call comes', function () {
    $body = ['domains' => ['oma-nimi.com'], 'total_cents' => 1199];
    $first = apiOrder('renew', $body, 'uusinta-1')->assertCreated();
    $again = apiOrder('renew', $body, 'uusinta-1')->assertCreated()->assertHeader('Idempotency-Replayed', 'true');

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and(Order::query()->count())->toBe(1)
        ->and($this->account->creditBalanceCents())->toBe(8801)
        ->and($this->registry->callCount('renew'))->toBe(1)
        ->and(Order::query()->sole()->agreements()->orderBy('id')->pluck('key')->all())->toBe(['our_terms', 'start_now']);
});

it('orders nothing when anything is wrong, and says what', function (string $kind, array $body, int $status, string $code, ?array $details = null, ?Closure $arrange = null) {
    if ($arrange !== null) {
        $arrange();
    }

    $answer = apiOrder($kind, $body)->assertStatus($status);

    expect($answer->json('error.code'))->toBe($code);

    if ($details !== null) {
        expect($answer->json('error.details'))->toBe($details);
    }

    expectNoOrder();
})->with([
    'another price' => ['register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 999], 409, 'price_changed', ['total_cents' => 1199]],
    'an agreement missing' => ['register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199, 'accept' => ['our_terms', 'start_now']], 422, 'agreements_required', ['missing' => ['dynadot_terms', 'icann_registrant_rights']]],
    'not at once' => ['renew', ['domains' => ['oma-nimi.com'], 'total_cents' => 1199, 'accept' => ['our_terms']], 422, 'agreements_required', ['missing' => ['start_now']]],
    'taken' => ['register', ['domains' => [['name' => 'uusi.com'], ['name' => 'varattu.com']], 'total_cents' => 2398], 409, 'domain_not_available', ['domain' => 'varattu.com'], fn () => test()->registry->taken('varattu.com')],
    'ours already' => ['register', ['domains' => [['name' => 'oma-nimi.com']], 'total_cents' => 1199], 409, 'domain_already_here', ['domain' => 'oma-nimi.com']],
    'an ending nobody sells' => ['register', ['domains' => [['name' => 'uusi.zz']], 'total_cents' => 1199], 409, 'not_for_sale', ['domain' => 'uusi.zz']],
    'years nobody sells' => ['register', ['domains' => [['name' => 'uusi.com', 'years' => 9]], 'total_cents' => 1199], 409, 'not_for_sale'],
    'twice in the list' => ['register', ['domains' => [['name' => 'uusi.com'], ['name' => 'UUSI.com']], 'total_cents' => 2398], 422, 'validation_failed'],
    'somebody else’s contact' => ['register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199, 'contact_id' => 999999], 422, 'validation_failed'],
    'a registry that doesn’t answer' => ['register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199], 503, 'registry_unavailable', null, fn () => test()->registry->failNext('check', RegistryError::retryable('timeout', 'No answer.'))],
    'a holder .fi won’t take' => ['register', ['domains' => [['name' => 'uusi.fi']], 'total_cents' => 1599], 422, 'holder_incomplete', null, fn () => test()->holder->update(['registration_number' => null])],
    'somebody else’s domain' => ['renew', ['domains' => ['muiden.com'], 'total_cents' => 1199], 422, 'validation_failed'],
    'years that can’t be renewed' => ['renew', ['domains' => ['oma-nimi.com'], 'years' => 5, 'total_cents' => 1199], 409, 'not_renewable'],
    'a domain nobody has' => ['transfer', ['domains' => [['name' => 'eikenenkaan.com', 'transfer_key' => 'AVAIN']], 'total_cents' => 1199], 409, 'domain_not_registered', ['domain' => 'eikenenkaan.com'], fn () => test()->domain->tld->costs()->create(['action' => 'transfer', 'years' => 1, 'cost_cents' => 900, 'currency' => 'EUR', 'source' => 'manual'])],
    'a transfer nobody sells' => ['transfer', ['domains' => [['name' => 'muualta.com', 'transfer_key' => 'AVAIN']], 'total_cents' => 1199], 409, 'not_for_sale'],
]);

it('needs enough credit, and doesn’t offer another way to pay', function () {
    app(Ledger::class)->debit($this->account, 9500, LedgerEntryType::Adjustment, 'Spent');

    expect(apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199])->assertStatus(402)->json('error.code'))->toBe('insufficient_credit')
        ->and(apiOrder('renew', ['domains' => ['oma-nimi.com'], 'total_cents' => 1199])->assertStatus(402)->json('error.code'))->toBe('insufficient_credit')
        ->and(Order::query()->exists())->toBeFalse()
        ->and($this->account->creditBalanceCents())->toBe(500);
});

it('hides a person from the public record unless they agreed to be shown, and shows a company', function () {
    $this->domain->tld->update(['supports_privacy' => true]);
    $person = Contact::factory()->for($this->account)->create(['type' => ContactType::Person, 'phone' => '+358401234567', 'postal_code' => '00100', 'country_code' => 'FI']);
    $register = fn (string $name, array $more = []) => apiOrder('register', ['domains' => [['name' => $name]], 'total_cents' => 1199] + $more);

    $register('yritys.com')->assertCreated();
    $register('piilossa.com', ['hide_holder' => true])->assertCreated();
    $register('henkilo.com', ['contact_id' => $person->id])->assertCreated();
    expect($register('julki.com', ['contact_id' => $person->id, 'hide_holder' => false])->assertUnprocessable()->json('error.code'))->toBe('holder_consent_required');
    $register('julki.com', ['contact_id' => $person->id, 'hide_holder' => false, 'holder_agrees' => true])->assertCreated();

    expect(array_map(fn (string $name): ?bool => $this->registry->isHidden($name), ['yritys.com', 'piilossa.com', 'henkilo.com', 'julki.com']))->toBe([false, true, true, false])
        // Where there is nothing to choose, nothing was chosen.
        ->and(apiOrder('register', ['domains' => [['name' => 'uusi.fi']], 'total_cents' => 1599])->assertCreated()->json('data.status'))->toBe('completed')
        ->and(Order::query()->latest('id')->firstOrFail()->whois_privacy)->toBeNull();
});

it('moves domains here with their keys, which never come back', function () {
    TldCost::factory()->for($this->domain->tld)->create(['action' => PriceAction::Transfer, 'years' => 1, 'cost_cents' => 900]);
    $fi = Tld::query()->where('name', 'fi')->sole();
    TldCost::factory()->for($fi)->create(['action' => PriceAction::Transfer, 'years' => 1, 'cost_cents' => 0]);
    PriceRule::create(['tld_id' => $fi->id, 'action' => PriceAction::Transfer, 'markup_percent_bp' => 0, 'markup_fixed_cents' => 0, 'minimum_margin_cents' => 0, 'rounding' => RoundingMode::None, 'is_active' => true]);
    $this->registry->transferable('muualta.com', 'AVAIN-1')->transferable('muualta.fi', 'AVAIN-2');

    $order = apiOrder('transfer', ['domains' => [['name' => 'muualta.com', 'transfer_key' => 'AVAIN-1']], 'total_cents' => 1199])->assertCreated();
    expect($order->json('data'))->toMatchArray(['status' => 'provisioning', 'total_cents' => 1199])
        ->and($order->json('data.items.0'))->toMatchArray(['type' => 'transfer', 'years' => 1, 'status' => 'provisioning'])
        ->and($order->getContent())->not->toContain('AVAIN')
        ->and(callApi('GET', '/domains/muualta.com')->json('data.status'))->toBe('transfer_pending');

    // Traficom takes nothing for it, so the order costs nothing and has no invoice.
    $free = apiOrder('transfer', ['domains' => [['name' => 'muualta.fi', 'transfer_key' => 'AVAIN-2']], 'total_cents' => 0])->assertCreated()->json('data');
    expect($free['items'][0]['years'])->toBeNull()
        ->and($free['paid_at'])->not->toBeNull()
        ->and(Invoice::query()->count())->toBe(1);

    callApi('POST', '/orders/transfer', ['domains' => [['name' => 'muualta2.com', 'transfer_key' => 'kaksi sanaa']], 'contact_id' => $this->holder->id, 'accept' => API_TERMS, 'total_cents' => 1199], ['Idempotency-Key' => 'x'])->assertUnprocessable();
});

it('renews several domains in one order, or none of them', function () {
    foreach (['a.com', 'b.com'] as $name) {
        $domain = Domain::factory()->for($this->account)->for($this->domain->tld)->create(['name' => $name, 'unicode_name' => $name, 'expires_at' => now()->addMonth()]);
        $this->registry->withDomain($name, $domain->expires_at->toImmutable());
    }

    Domain::query()->where('name', 'b.com')->update(['status' => 'redemption']);
    expect(apiOrder('renew', ['domains' => ['a.com', 'b.com'], 'total_cents' => 2398])->assertConflict()->json('error.code'))->toBe('not_renewable');
    expectNoOrder();

    Domain::query()->where('name', 'b.com')->update(['status' => 'active']);
    $order = apiOrder('renew', ['domains' => ['a.com', 'B.com'], 'total_cents' => 2398])->assertCreated()->json('data');
    expect(array_column($order['items'], 'domain'))->toBe(['a.com', 'b.com'])
        ->and($this->registry->callCount('renew'))->toBe(2);

    Queue::fake();
    apiOrder('renew', ['domains' => ['oma-nimi.com'], 'total_cents' => 1199])->assertCreated();
    expect(apiOrder('renew', ['domains' => ['oma-nimi.com'], 'total_cents' => 1199])->assertConflict()->json('error.code'))->toBe('change_pending');
});

it('refunds what a registry won’t do, and the order says so', function () {
    $this->registry->failNext('register', RegistryError::permanent('refused', 'Reserved name, for staff to read.'));
    $order = apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199])->assertCreated();

    expect($order->json('data.status'))->toBe('failed')
        ->and($order->json('data.items.0.status'))->toBe('failed')
        ->and($order->getContent())->not->toContain('for staff')
        ->and(callApi('GET', '/credit')->json('data.balance_cents'))->toBe(10000)
        ->and(callApi('GET', '/orders?status=failed')->json('data.*.id'))->toBe([$order->json('data.id')])
        ->and(callApi('GET', '/orders?status=completed')->json('data'))->toBe([]);
});

it('screens orders for fraud like any others: paid, and then a person looks', function () {
    app(SettingsRepository::class)->set('billing', 'fraud_brands', "nordea\nposti", null);
    $order = apiOrder('register', ['domains' => [['name' => 'nordea-turva.com']], 'total_cents' => 1199])->assertCreated();

    expect($order->json('data'))->toMatchArray(['status' => 'paid', 'being_checked' => true])
        ->and($order->json('data.items.0.status'))->toBe('pending')
        ->and(Order::query()->sole()->risk_status)->toBe(OrderRiskStatus::Review)
        // Why is nobody’s business but ours.
        ->and($order->getContent())->not->toContain('brand')
        ->and($this->registry->callCount('register'))->toBe(0);
});

it('is only for members who look after the money', function () {
    $technical = User::factory()->create();
    $this->account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    foreach (['register' => ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199], 'transfer' => ['domains' => [['name' => 'uusi.com', 'transfer_key' => 'x']], 'total_cents' => 1199], 'renew' => ['domains' => ['oma-nimi.com'], 'total_cents' => 1199]] as $kind => $body) {
        expect(apiOrder($kind, $body, token: apiToken($technical, $this->account))->assertForbidden()->json('error.code'))->toBe('role_forbidden');
    }

    expectNoOrder();
});

it('has a limit of its own on orders', function () {
    config()->set('northname.api.budgets.orders', 1);
    apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1])->assertConflict();
    apiOrder('register', ['domains' => [['name' => 'uusi.com']], 'total_cents' => 1199])->assertStatus(429);

    $names = array_map(fn (int $number): array => ['name' => "nimi{$number}.com"], range(1, 21));
    config()->set('northname.api.budgets.orders', 10);
    expect(apiOrder('register', ['domains' => $names, 'total_cents' => 1])->assertUnprocessable()->json('error.fields.domains'))->toBe(['It can have at most 20 of them.']);
});

it('shows orders and money of the token’s account only', function () {
    $other = Account::factory()->create();
    $other->users()->attach($this->user->id, ['role' => AccountRole::Owner->value]);
    $theirs = Order::factory()->for($other)->create(['status' => OrderStatus::Completed]);

    callApi('GET', "/orders/{$theirs->uuid}")->assertNotFound();
    callApi('GET', '/orders/jotain')->assertNotFound();
    callApi('GET', '/invoices/NN-2026-000001')->assertNotFound();
    expect(callApi('GET', '/orders')->json('data'))->toBe([])
        ->and(OrderItemStatus::Pending->value)->toBe('pending')
        ->and(RegistryOperation::query()->exists())->toBeFalse();
});
