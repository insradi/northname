<?php

use App\Billing\Ledger;
use App\Checkout\Checkout;
use App\Checkout\CheckoutProblem;
use App\ClientArea\DomainRenewals;
use App\ClientArea\DomainRestores;
use App\Enums\AccountRole;
use App\Enums\ApiErrorCode;
use App\Enums\ContactType;
use App\Enums\DomainStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\PromoCodeState;
use App\Livewire\ClientArea\OrderItems;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CheckoutPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItemDiscount;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Notifications\DomainExpiryNotice;
use App\Notifications\OrderPlaced;
use App\Payments\PaymentSettlement;
use App\Pricing\PriceQuoter;
use App\Promotions\Discounts;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use App\Storefront\CartManager;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P71: promo codes, from the cart to every later renewal. Prices without codes: .fi 15,99 €, .ax 25,99 €, .com 11,99 €.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    $settings = app(SettingsRepository::class);

    foreach (['bank_account_name' => 'Northname', 'bank_iban' => 'FI21 1234 5600 0007 85', 'bank_bic' => 'NDEAFIHH'] as $key => $value) {
        $settings->set('payments', $key, $value, null);
    }

    foreach (['seller_name' => 'Testi Domains', 'seller_address' => "Testikatu 1\n00100 Helsinki", 'seller_email' => 'laskut@example.org'] as $key => $value) {
        $settings->set('billing', $key, $value, null);
    }

    [$this->user, $this->account, $this->holder] = promoCustomer();
});

/**
 * Somebody who can order anything: a company in Finland.
 *
 * @return array{0: User, 1: Account, 2: Contact}
 */
function promoCustomer(string $email = 'maija@example.org'): array
{
    $user = User::factory()->create(['email' => $email]);
    $account = Account::factory()->create();
    $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);
    $holder = Contact::factory()->for($account)->create([
        'type' => ContactType::Organization, 'organization' => 'Testi Oy', 'registration_number' => '2834721-7', 'first_name' => 'Maija', 'last_name' => 'Meikäläinen',
        'email' => $email, 'phone' => '+3584012345'.random_int(10, 99), 'postal_code' => '00100', 'country_code' => 'FI', 'registry_data' => ['fi_holder_type' => 1], 'is_default' => true,
    ]);

    return [$user, $account, $holder];
}

/**
 * A cart with domains, and codes if there are any. A name may say for how many years: "nimi.ax:3".
 *
 * @param  list<string>  $domains
 * @param  list<PromoCode>  $codes
 */
function promoCart(?Account $account, array $domains, array $codes = []): Cart
{
    $cart = $account === null ? Cart::query()->create(['session_id' => 'guest']) : Cart::query()->firstOrCreate(['account_id' => $account->id]);

    foreach ($domains as $domain) {
        [$name, $years] = [...explode(':', $domain), 1];
        $tld = Tld::query()->where('name', substr($name, strrpos($name, '.') + 1))->sole();
        $quote = app(PriceQuoter::class)->quote($tld, PriceAction::Register, (int) $years);
        $cart->items()->create(['type' => OrderItemType::Register, 'tld_id' => $tld->id, 'domain_name' => $name, 'years' => (int) $years, 'price_cents' => $quote?->priceCents, 'currency' => 'EUR']);
    }

    $cart->promoCodes()->syncWithoutDetaching(array_map(fn (PromoCode $code): int => $code->id, $codes));

    return $cart;
}

/**
 * What each domain in a cart costs now.
 *
 * @return array<string, int>
 */
function promoPrices(Cart $cart, ?Account $account = null): array
{
    $prices = [];

    foreach (app(Checkout::class)->lines($cart, $account) as $line) {
        $prices[(string) $line['item']->domain_name] = (int) $line['quote']?->priceCents;
    }

    return $prices;
}

function promoOrder(Cart $cart, ?int $shown = null, ?PaymentGateway $gateway = PaymentGateway::BankTransfer): Order
{
    $terms = ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi', 'ax_regulation', 'start_now'];

    return app(Checkout::class)->place(test()->account, test()->user, $cart, test()->holder, $terms, $gateway, '203.0.113.7', null, $shown);
}

function payPromoOrder(Order $order): Order
{
    app(PaymentSettlement::class)->receive($order->paymentRequests()->sole(), $order->total_cents, 'bank-'.$order->id);

    return $order->refresh();
}

it('works out what a code takes off', function (array $code, int $price, int $year, int $years, int $off) {
    expect(PromoCode::factory()->make($code)->offCents($price, $year, $years))->toBe($off);
})->with([
    'per cent, rounded to the cent' => [['percent_bp' => 2000], 1599, 1599, 1, 320],
    'half a cent goes to the customer' => [['percent_bp' => 1250], 1204, 1204, 1, 151],
    'only the first of three years' => [['percent_bp' => 2000], 6899, 2599, 3, 520],
    'all three years' => [['percent_bp' => 2000, 'every_year' => true], 6899, 2599, 3, 1380],
    'an amount, once' => [['percent_bp' => null, 'amount_cents' => 300], 6899, 2599, 3, 300],
    'an amount for each year' => [['percent_bp' => null, 'amount_cents' => 300, 'every_year' => true], 6899, 2599, 3, 900],
    'never more than the first year costs' => [['percent_bp' => null, 'amount_cents' => 9900], 6899, 2599, 3, 2599],
    'all of it' => [['percent_bp' => 10000, 'every_year' => true], 6899, 2599, 3, 6899],
]);

it('takes a code off what it is for, and nothing else', function () {
    TldCost::factory()->for(Tld::query()->where('name', 'ax')->sole())->create(['action' => PriceAction::Register, 'years' => 3, 'cost_cents' => 5500]);
    $code = PromoCode::factory()->create(['endings' => ['com', 'ax']]);

    expect(promoPrices(promoCart($this->account, ['a.com', 'b.fi', 'c.ax:3'], [$code])))->toBe(['a.com' => 959, 'b.fi' => 1599, 'c.ax' => 6899 - 520]);

    // One that is for renewals only does nothing in a cart.
    $code->update(['actions' => ['renew']]);
    expect(promoPrices(Cart::query()->sole()))->toBe(['a.com' => 1199, 'b.fi' => 1599, 'c.ax' => 6899]);
});

it('gives each domain the best that its codes allow', function () {
    $alone = PromoCode::factory()->create(['code' => 'ALONE']);
    $one = PromoCode::factory()->create(['code' => 'ONE', 'percent_bp' => null, 'amount_cents' => 100, 'combines' => true]);
    $two = PromoCode::factory()->create(['code' => 'TWO', 'percent_bp' => null, 'amount_cents' => 200, 'combines' => true]);

    // ALONE takes 2,40 € off .com and 3,20 € off .fi; the other two together 3 €.
    $cart = promoCart($this->account, ['a.com', 'b.fi'], [$alone, $one, $two]);
    $lines = app(Checkout::class)->lines($cart);

    expect(promoPrices($cart))->toBe(['a.com' => 899, 'b.fi' => 1279])
        ->and($lines[0]['quote']?->discount?->names())->toBe('ONE, TWO')
        ->and($lines[1]['quote']?->discount?->names())->toBe('ALONE');

    // Together they never take off more than the price.
    $two->update(['is_active' => false]);
    $big = PromoCode::factory()->create(['percent_bp' => 9500, 'combines' => true]);
    $cart->promoCodes()->attach($big);
    expect(promoPrices($cart)['a.com'])->toBe(0);
});

it('counts domains towards its limits, and uses the last one where it takes off the most', function () {
    $each = PromoCode::factory()->create(['most_uses_each' => 1]);
    expect(promoPrices(promoCart($this->account, ['a.com', 'b.fi', 'c.com'], [$each])))->toBe(['a.com' => 1199, 'b.fi' => 1279, 'c.com' => 1199]);

    $order = promoOrder(Cart::query()->sole());
    expect($order->discount_cents)->toBe(320)
        ->and($each->uses())->toBe(1)
        ->and($each->left($this->account))->toBe(0)
        ->and($each->state())->toBe(PromoCodeState::Open);

    // This customer has used it; another one hasn't.
    expect(promoPrices(promoCart($this->account, ['d.com'], [$each])))->toBe(['d.com' => 1199]);
    [, $other] = promoCustomer('olli@example.org');
    expect(promoPrices(promoCart($other, ['d.com'], [$each])))->toBe(['d.com' => 959]);

    // An order nobody pays gives the use back.
    $this->travel(8)->days();
    $this->artisan('orders:expire')->assertSuccessful();
    expect($each->uses($this->account))->toBe(0)
        ->and(promoPrices(Cart::query()->where('account_id', $this->account->id)->sole()))->toBe(['d.com' => 959]);
});

it('gives the use back when the registry refuses the domain, and refunds what was paid', function () {
    $code = PromoCode::factory()->create(['most_uses' => 1]);
    $order = promoOrder(promoCart($this->account, ['viety.com'], [$code]));
    expect($code->state())->toBe(PromoCodeState::UsedUp);

    $this->registry->failNext('register', RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, 'Somebody was quicker.'));
    payPromoOrder($order);

    expect($order->items()->sole()->status)->toBe(OrderItemStatus::Failed)
        ->and($this->account->creditBalanceCents())->toBe(959)
        ->and($code->state())->toBe(PromoCodeState::Open);
});

it('lets guests type codes in the cart, and says what each does', function () {
    PromoCode::factory()->create(['code' => 'SPRING']);
    PromoCode::factory()->create(['code' => 'FI-ONLY', 'endings' => ['fi'], 'every_year' => true]);
    PromoCode::factory()->create(['code' => 'OVER', 'ends_at' => now()->subDay()]);
    PromoCode::factory()->create(['code' => 'SOON', 'starts_at' => now()->addWeek()]);
    PromoCode::factory()->create(['code' => 'STOPPED', 'is_active' => false]);
    app(CartManager::class)->add(Tld::query()->where('name', 'com')->sole(), 'kauppa.com', 1199);

    $page = Livewire::test(CartPage::class, ['locale' => 'en'])
        ->assertSee('Promo code')
        ->set('promoCode', ' spring ')->call('addCode')
        ->assertSet('promoCode', '')
        ->assertSeeText('SPRING')
        ->assertSeeText('20% off the first year')
        ->assertSeeText('€9.59')
        ->assertSeeText('instead of €11.99')
        ->assertSeeText('then €11.99/yr');

    // One for something else stays, and says why it does nothing.
    $page->set('promoCode', 'fi-only')->call('addCode')->assertSeeText('It isn’t used, because it is for something else: new domains · .fi.')->assertSeeText('€9.59');

    foreach ([
        'over' => 'The code OVER has ended.',
        'soon' => 'The code SOON can be used from',
        'stopped' => 'We don’t know the code STOPPED.',
        'nonsense' => 'We don’t know the code NONSENSE.',
        '' => 'Write the code first.',
    ] as $typed => $problem) {
        $page->set('promoCode', $typed)->call('addCode')->assertSeeText($problem);
    }

    $page->call('removeCode', PromoCode::query()->where('code', 'SPRING')->sole()->id)->assertDontSeeText('SPRING')->assertDontSeeText('€9.59');

    // So many tries a minute.
    foreach (range(1, 4) as $try) {
        $page->set('promoCode', "guess{$try}")->call('addCode');
    }

    $page->assertSeeText('Too many wrong tries.');
});

it('takes a guest’s codes along into the account', function () {
    $code = PromoCode::factory()->create(['most_uses_each' => 1]);
    promoOrder(promoCart($this->account, ['ensimmainen.com'], [$code]));
    app(CartManager::class)->add(Tld::query()->where('name', 'com')->sole(), 'toinen.com', 1199);
    app(CartManager::class)->addCode($code->code);
    expect(promoPrices(Cart::query()->whereNull('account_id')->sole()))->toBe(['toinen.com' => 959]);

    $this->actingAs($this->user);
    event(new Login('web', $this->user, false));

    // Only now it shows that this customer has used it already.
    expect(Cart::query()->sole()->promoCodes()->pluck('code')->all())->toBe([$code->code]);
    Livewire::test(CartPage::class, ['locale' => 'en'])
        ->assertSeeText("You have used the code {$code->code} already. It is good for 1 domain.")
        ->assertSeeText('€11.99')
        ->assertDontSeeText('instead of');
});

it('keeps with the order what each code took off, and says so everywhere', function () {
    $code = PromoCode::factory()->create(['code' => 'SPRING']);
    $order = promoOrder(promoCart($this->account, ['kauppa.com', 'kauppa.fi'], [$code]), 959 + 1279);
    $items = $order->items()->orderBy('id')->get();

    expect($order->total_cents)->toBe(959 + 1279)
        ->and($order->discount_cents)->toBe(240 + 320)
        ->and($order->paymentRequests()->sole()->amount_cents)->toBe(959 + 1279)
        ->and($items->pluck('amount_cents')->all())->toBe([959, 1279])
        ->and($items->pluck('discount_cents')->all())->toBe([240, 320])
        ->and($items->pluck('cost_cents')->all())->toBe([900, 1200])
        ->and(OrderItemDiscount::query()->orderBy('id')->get(['code', 'amount_cents', 'is_kept'])->toArray())->toBe([
            ['code' => 'SPRING', 'amount_cents' => 240, 'is_kept' => false], ['code' => 'SPRING', 'amount_cents' => 320, 'is_kept' => false],
        ])
        ->and(AuditLog::query()->where('event', 'order.placed')->sole()->context)->toMatchArray(['total_cents' => 2238, 'discount_cents' => 560])
        // The next cart starts without it.
        ->and(Cart::query()->sole()->promoCodes()->exists())->toBeFalse();

    $email = (string) (new OrderPlaced($order))->toMail($this->user)->render();
    expect(readable($email))->toContain('Total: €22.38')->toContain('€5.60 has been taken off already (SPRING).')->toContain('kauppa.com renews at €11.99/yr');

    payPromoOrder($order);
    $invoice = Invoice::query()->sole();
    expect($invoice->total_cents)->toBe(2238)
        ->and($invoice->lines()->orderBy('id')->value('description'))->toBe('kauppa.com — registration, 1 year (€2.40 off with SPRING)');

    Livewire::actingAs($this->user)->test(OrderItems::class, ['of' => $order])
        ->assertSeeText('€9.59')->assertSeeText('instead of €11.99')->assertSeeText('(SPRING)')->assertSeeText('then €11.99/yr');
});

it('orders nothing when the total is another one than the customer has seen', function () {
    $code = PromoCode::factory()->create(['most_uses' => 1]);
    $cart = promoCart($this->account, ['kauppa.com'], [$code]);
    $quotes = array_column(app(Checkout::class)->lines($cart), 'quote');

    // The code ends while the page is open.
    $code->update(['ends_at' => now()]);
    expect(fn () => promoOrder($cart, 959))->toThrow(function (CheckoutProblem $problem) {
        expect($problem->reason)->toBe(ApiErrorCode::PriceChanged)->and($problem->getMessage())->toBe('The total has changed. Check it, and order again.');
    });
    expect(Order::query()->exists())->toBeFalse();
    $code->update(['ends_at' => null]);

    // Somebody else takes the last use while this order is written.
    [$user, $account, $holder] = promoCustomer('nopea@example.org');
    [$mine, $this->user, $this->account, $this->holder] = [[$this->user, $this->account, $this->holder], $user, $account, $holder];
    promoOrder(promoCart($account, ['nopea.com'], [$code]));
    [$this->user, $this->account, $this->holder] = $mine;

    expect(app(Discounts::class)->claim($quotes, $this->account))->toBeFalse()
        ->and(fn () => promoOrder($cart, 959))->toThrow(CheckoutProblem::class)
        ->and(Order::query()->where('account_id', $this->account->id)->exists())->toBeFalse()
        ->and($cart->items()->count())->toBe(1);
});

it('shows the new total at checkout before anything is ordered', function () {
    $code = PromoCode::factory()->create(['code' => 'SPRING']);
    promoCart($this->account, ['kauppa.com'], [$code]);

    $page = Livewire::actingAs($this->user)->test(CheckoutPage::class, ['locale' => 'en'])
        ->assertSeeText('€9.59')
        ->set('gateway', 'bank_transfer')
        ->set('accepted', array_fill_keys(['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], true));
    $code->update(['is_active' => false]);

    $page->call('place')->assertSet('problem', 'The total has changed. Check it, and order again.')->assertSeeText('Order and pay · €11.99');
    expect(Order::query()->exists())->toBeFalse();

    $page->call('place')->assertHasNoErrors()->assertRedirect();
    expect(Order::query()->sole()->total_cents)->toBe(1199);
});

it('starts at once when a code leaves nothing to pay', function () {
    $code = PromoCode::factory()->create(['percent_bp' => 10000, 'most_uses_each' => 1]);
    $order = promoOrder(promoCart($this->account, ['ilmainen.com'], [$code]), 0, null)->refresh();

    expect($order->total_cents)->toBe(0)
        ->and($order->paymentRequests()->exists())->toBeFalse()
        ->and($order->status)->toBe(OrderStatus::Completed)
        ->and(Domain::query()->sole()->status)->toBe(DomainStatus::Active);
});

it('keeps a discount for every year with the domain, whatever becomes of the code', function () {
    $code = PromoCode::factory()->create(['code' => 'FOREVER', 'every_year' => true, 'most_uses' => 1]);
    $cart = promoCart($this->account, ['pysyva.com'], [$code]);
    Livewire::actingAs($this->user)->test(CartPage::class, ['locale' => 'en'])->assertSeeText('20% off every year, renewals too')->assertSeeText('then €9.59/yr');

    $order = payPromoOrder(promoOrder($cart));
    $domain = Domain::query()->where('name', 'pysyva.com')->sole();
    expect($domain->promoCodes()->pluck('code')->all())->toBe(['FOREVER'])
        ->and(readable((string) (new OrderPlaced($order))->toMail($this->user)->render()))->toContain('pysyva.com renews at €9.59/yr');

    // Used up, ended and switched off: the promise stays.
    $code->update(['ends_at' => now()->addMinute(), 'is_active' => false]);
    app(Ledger::class)->credit($this->account, 5000, LedgerEntryType::TopUp, 'Test');
    $domain->update(['expires_at' => now()->addDays(10), 'auto_renew' => true]);
    $this->registry->withDomain('pysyva.com', now()->addDays(10)->toImmutable());
    $this->artisan('domains:renewals')->assertSuccessful();

    $renewal = Order::query()->latest('id')->firstOrFail();
    expect($renewal->total_cents)->toBe(959)
        ->and($renewal->discount_cents)->toBe(240)
        ->and($renewal->user_id)->toBeNull()
        ->and($this->account->creditBalanceCents())->toBe(5000 - 959)
        ->and(OrderItemDiscount::query()->latest('id')->value('is_kept'))->toBeTrue()
        // A renewal is no new use of the code.
        ->and($code->uses())->toBe(1);

    // The registry's restore fee is another matter, but the year in it has the discount.
    TldCost::factory()->for($domain->tld)->create(['action' => PriceAction::Restore, 'years' => 1, 'cost_cents' => 8000]);
    $domain->refresh()->update(['status' => DomainStatus::Redemption]);
    expect(app(DomainRestores::class)->quote($domain)?->priceCents)->toBe(10099 + 959);
});

it('tells a domain’s own price in the reminder and on its page', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $code = PromoCode::factory()->create(['code' => 'FOREVER', 'every_year' => true]);
    $domain->promoCodes()->attach($code);
    $domain->update(['auto_renew' => false, 'expires_at' => now()->addDays(29)]);

    $this->artisan('domains:renewals')->assertSuccessful();
    Notification::assertSentTo($user, DomainExpiryNotice::class, fn (DomainExpiryNotice $notice): bool => $notice->facts['renew_cents'] === 959);

    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertOk()
        ->assertSeeText('This domain keeps a discount: 20% off every year, renewals too (FOREVER).')
        ->assertSeeText('1 year · €9.59 · until')
        ->assertSeeText('Without the discount: 1 year €11.99.');

    // Typing it again is no mistake, whatever became of it: the discount is still there.
    foreach ([[], ['most_uses' => 1, 'most_uses_each' => 1], ['ends_at' => now()->subDay()], ['is_active' => false]] as $state) {
        $code->forceFill($state)->save();
        $this->actingAs($user)->get(route('account.domains.show', ['domain' => $domain, 'code' => 'forever']))->assertOk()
            ->assertSeeText('FOREVER: 20% off every year, renewals too')
            ->assertSeeText('1 year · €9.59 · until')
            ->assertDontSee('id="renew-code-problem"', false);
    }

    // Beside one that isn't known the mistake is told.
    $this->get(route('account.domains.show', ['domain' => $domain, 'code' => 'forever, typo']))->assertSeeText('We don’t know the code TYPO.');

    // It belongs to the domain, not to who had it first.
    $domain->update(['account_id' => Account::factory()->create()->id]);
    expect(app(DomainRenewals::class)->options($domain->refresh())[1]->priceCents)->toBe(959);
});

it('takes a code for a renewal, once the customer has seen what it does', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $code = PromoCode::factory()->create(['code' => 'RENEW1', 'percent_bp' => null, 'amount_cents' => 100, 'actions' => ['renew'], 'most_uses_each' => 1]);
    PromoCode::factory()->create(['code' => 'NEWONLY']);
    $page = fn (string $typed) => $this->actingAs($user)->get(route('account.domains.show', ['domain' => $domain, 'code' => $typed]))->assertOk();
    $order = fn (string $typed) => $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'bank_transfer', 'start_now' => '1', 'code' => $typed]);

    $page('')->assertSeeText('Have a promo code?')->assertSeeText('1 year · €11.99 · until')->assertDontSeeText('Without the discount')->assertDontSee('name="code" value="RENEW1"', false);
    $page('renew1')->assertSeeText('RENEW1: €1.00 off the first year')
        ->assertSeeText('1 year · €10.99 · until')
        ->assertSeeText('Without the discount: 1 year €11.99.')
        ->assertSee('<input type="hidden" name="code" value="renew1">', false)
        // Nobody types it when the domain renews by itself.
        ->assertSeeText('doesn’t cover the €11.99 a year costs');
    $page('newonly')->assertSeeText('It isn’t used, because it is for something else: new domains.')->assertDontSeeText('Without the discount');
    $page('typo')->assertSeeText('We don’t know the code TYPO.');

    // Nobody pays the full price believing that a code counts.
    $order('newonly')->assertSessionHasErrorsIn('renew', ['years' => 'It isn’t used, because it is for something else: new domains.']);
    $order('typo')->assertSessionHasErrorsIn('renew', ['years']);
    expect(Order::query()->exists())->toBeFalse();

    $order('renew1')->assertSessionHasNoErrors();
    expect(Order::query()->sole()->total_cents)->toBe(1099)
        ->and($code->uses())->toBe(1)
        ->and($domain->promoCodes()->exists())->toBeFalse();
});

it('renews without a way to pay when a code leaves nothing to pay', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    PromoCode::factory()->create(['code' => 'GIFT', 'percent_bp' => 10000, 'actions' => ['renew']]);

    $this->actingAs($user)->get(route('account.domains.show', ['domain' => $domain, 'code' => 'GIFT']))->assertOk()->assertDontSee('id="renew-gateway"', false);
    $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'start_now' => '1', 'code' => 'GIFT'])->assertSessionHasNoErrors();

    expect(Order::query()->sole()->status)->toBe(OrderStatus::Completed)
        ->and($domain->refresh()->expires_at?->toDateString())->toBe(now()->addMonths(3)->addYear()->toDateString());
});

it('lets a domain keep nothing once it has left', function () {
    $code = PromoCode::factory()->create(['every_year' => true, 'most_uses_each' => 1]);
    payPromoOrder(promoOrder(promoCart($this->account, ['kaynyt.com'], [$code])));
    $domain = Domain::query()->sole();
    $domain->update(['status' => DomainStatus::Deleted]);
    $this->registry->drop('kaynyt.com');

    payPromoOrder(promoOrder(promoCart($this->account, ['kaynyt.com'])));
    expect($domain->refresh()->status)->toBe(DomainStatus::Active)
        ->and($domain->promoCodes()->exists())->toBeFalse();
});
