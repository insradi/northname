<?php

use App\Checkout\Checkout;
use App\Checkout\CheckoutProblem;
use App\Checkout\PaymentMethods;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Legal\LegalDocuments;
use App\Livewire\Storefront\CheckoutPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\OrderExpired;
use App\Notifications\OrderPlaced;
use App\Orders\OrderFulfilment;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'bank_account_name', 'Northname', null);
    $settings->set('payments', 'bank_iban', 'FI21 1234 5600 0007 85', null);
    $settings->set('payments', 'bank_bic', 'NDEAFIHH', null);

    $this->user = User::factory()->create();
    $this->account = Account::factory()->create();
    $this->account->users()->attach($this->user->id, ['role' => AccountRole::Owner->value]);
});

/**
 * A cart holding the given names at today's prices (.fi 15,99 €, .ax 25,99 €, .com 11,99 €).
 */
function cartWith(Account $account, string ...$domains): Cart
{
    $cart = Cart::query()->create(['account_id' => $account->id]);
    $prices = ['fi' => 1599, 'ax' => 2599, 'com' => 1199];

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

    return $cart;
}

function finnishCompany(Account $account, array $overrides = []): Contact
{
    return Contact::factory()->for($account)->create($overrides + [
        'type' => ContactType::Organization,
        'organization' => 'Testi Oy',
        'registration_number' => '2834721-7',
        'first_name' => 'Maija',
        'last_name' => 'Meikäläinen',
        'phone' => '+358401234567',
        'postal_code' => '00100',
        'country_code' => 'FI',
        'registry_data' => ['fi_holder_type' => 1],
    ]);
}

const ALL_TERMS = ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi', 'ax_regulation', 'start_now'];

it('places an order for a mixed .fi, .ax and .com cart with a payment request', function () {
    $cart = cartWith($this->account, 'kauppa.fi', 'kauppa.ax', 'kauppa.com');
    $contact = finnishCompany($this->account);

    $order = app(Checkout::class)->place($this->account, $this->user, $cart, $contact, ALL_TERMS, PaymentGateway::BankTransfer, '203.0.113.7');

    $order->refresh();
    $items = $order->items()->orderBy('id')->get();
    $request = $order->paymentRequests()->sole();

    expect($order->status)->toBe(OrderStatus::PendingPayment)
        ->and($order->contact_id)->toBe($contact->id)
        ->and($order->user_id)->toBe($this->user->id)
        ->and($order->total_cents)->toBe(1599 + 2599 + 1199)
        ->and($order->vat_cents)->toBe(0)
        ->and($items->pluck('domain_name')->all())->toBe(['kauppa.fi', 'kauppa.ax', 'kauppa.com'])
        ->and($items->pluck('amount_cents')->all())->toBe([1599, 2599, 1199])
        ->and($items->pluck('cost_cents')->all())->toBe([1200, 2000, 900])
        ->and($items->every(fn ($item) => $item->status === OrderItemStatus::Pending))->toBeTrue()
        ->and($order->agreements()->orderBy('key')->pluck('key')->all())->toBe(collect(ALL_TERMS)->sort()->values()->all())
        ->and($order->agreements()->where('key', 'traficom_fi')->value('ip_address'))->toBe('203.0.113.7')
        ->and($request->gateway)->toBe(PaymentGateway::BankTransfer)
        ->and($request->status)->toBe(PaymentRequestStatus::Open)
        ->and($request->amount_cents)->toBe($order->total_cents)
        ->and($request->expires_at?->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and($order->expires_at?->equalTo($request->expires_at))->toBeTrue()
        ->and($cart->items()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'order.placed')->count())->toBe(1)
        ->and($this->registry->callCount('check'))->toBe(3);

    Notification::assertSentTo($this->user, OrderPlaced::class);
});

it('only asks for the terms of the registries in the cart', function () {
    $cart = cartWith($this->account, 'pelkka.com');

    $order = app(Checkout::class)->place($this->account, $this->user, $cart, finnishCompany($this->account), ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], PaymentGateway::BankTransfer);

    expect($order->agreements()->count())->toBe(4);
});

it('refuses without every registry’s terms, and saves nothing', function () {
    $cart = cartWith($this->account, 'kauppa.fi', 'kauppa.com');

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, finnishCompany($this->account), ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], PaymentGateway::BankTransfer))
        ->toThrow(CheckoutProblem::class, 'domain name regulation for .fi');

    expect(Order::query()->count())->toBe(0)
        ->and($cart->items()->count())->toBe(2);
});

it('refuses a .fi order for a person in Finland without a valid identity code', function () {
    $cart = cartWith($this->account, 'henkilo.fi');
    $person = Contact::factory()->for($this->account)->create(['type' => ContactType::Person, 'country_code' => 'FI', 'postal_code' => '00100', 'registry_data' => ['fi_identity' => '010101-1234']]);

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, $person, ALL_TERMS, PaymentGateway::BankTransfer))
        ->toThrow(CheckoutProblem::class, 'personal identity code');

    expect(Order::query()->count())->toBe(0);
});

it('removes a name somebody else registered in the meantime', function () {
    $this->registry->taken('myohassa.fi');
    $cart = cartWith($this->account, 'myohassa.fi', 'vapaa.com');

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, finnishCompany($this->account), ALL_TERMS, PaymentGateway::BankTransfer))
        ->toThrow(CheckoutProblem::class, 'myohassa.fi is no longer available');

    expect($cart->items()->pluck('domain_name')->all())->toBe(['vapaa.com'])
        ->and(Order::query()->count())->toBe(0);
});

it('refuses when the registry cannot confirm the names are free', function () {
    $this->registry->failNext('check', RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'down'));
    $cart = cartWith($this->account, 'kauppa.com');

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, finnishCompany($this->account), ALL_TERMS, PaymentGateway::BankTransfer))
        ->toThrow(CheckoutProblem::class, 'could not confirm');

    expect(Order::query()->count())->toBe(0);
});

it('shows a changed price and asks the customer to place the order again', function () {
    $cart = cartWith($this->account, 'kallis.fi');
    $cart->items()->update(['price_cents' => 999]);

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, finnishCompany($this->account), ALL_TERMS, PaymentGateway::BankTransfer))
        ->toThrow(CheckoutProblem::class, 'kallis.fi has changed');

    expect($cart->items()->value('price_cents'))->toBe(1599)
        ->and(Order::query()->count())->toBe(0);
});

it('refuses a payment method that is not set up', function () {
    $cart = cartWith($this->account, 'kauppa.com');

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, finnishCompany($this->account), ALL_TERMS, PaymentGateway::PayPal))
        ->toThrow(CheckoutProblem::class, 'payment method');
});

it('refuses another account’s contact as the holder', function () {
    $cart = cartWith($this->account, 'kauppa.com');
    $stranger = finnishCompany(Account::factory()->create());

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, $stranger, ALL_TERMS, PaymentGateway::BankTransfer))
        ->toThrow(CheckoutProblem::class);
});

it('cancels unpaid orders after the deadline and tells the customer', function () {
    $cart = cartWith($this->account, 'odottaa.fi');
    $order = app(Checkout::class)->place($this->account, $this->user, $cart, finnishCompany($this->account), ALL_TERMS, PaymentGateway::BankTransfer);
    $paid = Order::factory()->for($this->account)->create(['status' => OrderStatus::Paid, 'expires_at' => now()->subDay()]);

    $this->artisan('orders:expire')->assertSuccessful();
    expect($order->fresh()?->status)->toBe(OrderStatus::PendingPayment);

    $this->travel(8)->days();
    $this->artisan('orders:expire')->assertSuccessful();

    expect($order->fresh()?->status)->toBe(OrderStatus::Expired)
        ->and($order->items()->sole()->status)->toBe(OrderItemStatus::Cancelled)
        ->and($order->paymentRequests()->sole()->status)->toBe(PaymentRequestStatus::Expired)
        ->and($paid->fresh()?->status)->toBe(OrderStatus::Paid);

    Notification::assertSentTo($this->user, OrderExpired::class);
});

it('registers the domains to the holder chosen at checkout, not the default contact', function () {
    Contact::factory()->for($this->account)->create(['is_default' => true]);
    $holder = finnishCompany($this->account);
    $cart = cartWith($this->account, 'haltija.com');
    $order = app(Checkout::class)->place($this->account, $this->user, $cart, $holder, ALL_TERMS, PaymentGateway::BankTransfer);
    $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);

    app(OrderFulfilment::class)->start($order);

    expect(Domain::query()->where('name', 'haltija.com')->sole()->contacts()->pluck('contacts.id')->unique()->all())->toBe([$holder->id]);
});

it('checks out from the page: saves the new holder, then shows the order', function () {
    cartWith($this->account, 'sivu.fi');

    Livewire::actingAs($this->user)
        ->test(CheckoutPage::class, ['locale' => 'en'])
        ->set('contactChoice', 'new')
        ->set('contact.type', 'person')
        ->set('contact.first_name', 'Etunimi')
        ->set('contact.last_name', 'Sukunimi')
        ->set('contact.email', 'etunimi@example.fi')
        ->set('contact.phone', '040 123 4567')
        ->set('contact.address_line1', 'Testikatu 2')
        ->set('contact.city', 'Helsinki')
        ->set('contact.postal_code', '00100')
        ->set('contact.country_code', 'FI')
        ->set('contact.fi_identity', '031294-311W')
        ->set('accepted', ['our_terms' => true, 'traficom_fi' => true, 'start_now' => true])
        ->set('gateway', 'bank_transfer')
        ->call('place')
        ->assertHasNoErrors()
        ->assertRedirect(route('account.orders.show', Order::query()->sole()->uuid));

    $contact = Contact::query()->where('account_id', $this->account->id)->sole();

    expect($contact->phone)->toBe('+358401234567')
        ->and($contact->is_default)->toBeTrue()
        ->and($contact->registry_data)->toBe(['fi_identity' => '031294-311W'])
        ->and(Order::query()->sole()->contact_id)->toBe($contact->id);
});

it('points at the fields that need fixing', function () {
    cartWith($this->account, 'sivu.fi');

    Livewire::actingAs($this->user)
        ->test(CheckoutPage::class, ['locale' => 'en'])
        ->set('contact.type', 'person')
        ->set('contact.first_name', 'Etunimi')
        ->set('contact.last_name', 'Sukunimi')
        ->set('contact.phone', 'not a number')
        ->set('contact.address_line1', 'Testikatu 2')
        ->set('contact.city', 'Helsinki')
        ->set('contact.postal_code', '100')
        ->set('contact.country_code', 'FI')
        ->set('contact.fi_identity', '010101-1234')
        ->call('place')
        ->assertHasErrors(['contact.phone', 'contact.postal_code', 'contact.fi_identity'])
        ->assertSet('problem', 'Please check the holder’s details.');

    expect(Order::query()->count())->toBe(0);
});

it('starts at once only when asked to, and records it with the version of our own texts', function () {
    expect(fn () => app(Checkout::class)->place($this->account, $this->user, cartWith($this->account, 'kauppa.com'), finnishCompany($this->account), ['our_terms', 'dynadot_terms', 'icann_registrant_rights'], PaymentGateway::BankTransfer))
        ->toThrow(CheckoutProblem::class, 'Please accept that we start at once.');

    $order = app(Checkout::class)->place($this->account, $this->user, Cart::query()->sole(), finnishCompany($this->account), ALL_TERMS, PaymentGateway::BankTransfer);
    $texts = app(LegalDocuments::class);
    $startNow = $order->agreements()->where('key', 'start_now')->sole();

    expect($startNow->getAttribute('version'))->toBe($texts->version('refunds'))
        ->and($startNow->getAttribute('url'))->toBe(url('/en/refunds#withdrawal'))
        ->and($order->agreements()->where('key', 'our_terms')->value('version'))->toBe($texts->version('terms'));
});

it('chooses no payment method for the customer, and lists the one that can offer credit last', function () {
    $settings = app(SettingsRepository::class);

    foreach (['paypal_client_id' => 'client', 'paypal_client_secret' => 'secret', 'btcpay_url' => 'https://btcpay.test', 'btcpay_store_id' => 'STORE1', 'btcpay_api_key' => 'key', 'btcpay_webhook_secret' => 'secret'] as $key => $value) {
        $settings->set('payments', $key, $value, null);
    }

    expect(array_keys(app(PaymentMethods::class)->available($this->account, 1199)))->toBe(['bank_transfer', 'btcpay', 'paypal']);

    cartWith($this->account, 'kauppa.com');
    $contact = finnishCompany($this->account);

    Livewire::actingAs($this->user)
        ->test(CheckoutPage::class, ['locale' => 'en'])
        ->assertSet('gateway', '')
        ->assertSee('Order and pay')
        ->assertSee('I ask you to register or move the domains at once, and I accept that my right of withdrawal ends when that is done.')
        ->assertSee('Automatic renewal is on from the start')
        ->set('contactChoice', (string) $contact->id)
        ->set('accepted', array_fill_keys(ALL_TERMS, true))
        ->call('place')
        ->assertSet('problem', 'Choose a payment method.');

    expect(Order::query()->count())->toBe(0);
});

it('says when the domains in the cart would renew by themselves, which is sooner for .ax', function (array $domains, string $lead) {
    cartWith($this->account, ...$domains);

    Livewire::actingAs($this->user)
        ->test(CheckoutPage::class, ['locale' => 'en'])
        ->assertSee("if it covers the price, {$lead} before it expires.");
})->with([
    'without .ax' => [['kauppa.fi', 'kauppa.com'], '14 days'],
    'with .ax' => [['kauppa.fi', 'kauppa.ax'], '14 days (21 days for .ax)'],
]);

it('sends the terms and the instructions on withdrawal with the order confirmation', function () {
    $order = app(Checkout::class)->place($this->account, $this->user, cartWith($this->account, 'kauppa.com'), finnishCompany($this->account), ALL_TERMS, PaymentGateway::BankTransfer);

    Notification::assertSentTo($this->user, OrderPlaced::class, function (OrderPlaced $notification) use ($order): bool {
        $mail = $notification->toMail($this->user);
        $attachment = $mail->rawAttachments[0] ?? null;

        return $notification->order->is($order)
            && $attachment !== null
            && str_starts_with((string) $attachment['data'], '%PDF-')
            && $attachment['options']['mime'] === 'application/pdf'
            && str_contains(implode(' ', $mail->outroLines), 'your right of withdrawal ends when the registry has carried out the order')
            && str_contains(implode(' ', $mail->outroLines), 'the withdrawal form are attached');
    });
});

it('sends visitors who are not signed in to sign in first', function () {
    $this->get('/en/checkout')->assertRedirect('/login');
});

it('shows an order only to its account', function () {
    $order = app(Checkout::class)->place($this->account, $this->user, cartWith($this->account, 'oma.com'), finnishCompany($this->account), ALL_TERMS, PaymentGateway::BankTransfer);

    $this->actingAs($this->user)->get(route('account.orders.show', $order->uuid))
        ->assertOk()
        ->assertSee('oma.com')
        ->assertSee('Please pay with Bank transfer by', false)
        ->assertSee('Northname’s terms of service</a> (', false)
        ->assertSee('That we start at once</a> (', false);

    $this->actingAs(User::factory()->create())->get(route('account.orders.show', $order->uuid))->assertNotFound();
});
