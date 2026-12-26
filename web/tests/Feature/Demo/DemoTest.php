<?php

use App\Checkout\Checkout;
use App\Checkout\PaymentMethods;
use App\Demo\Demo;
use App\Demo\DemoRegistry;
use App\Demo\DemoShop;
use App\Enums\AccountRole;
use App\Enums\DomainStatus;
use App\Enums\MailStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\RegistryBackend;
use App\Health\HealthChecks;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Account;
use App\Models\Contact;
use App\Models\DemoEmail;
use App\Models\Domain;
use App\Models\MailLog;
use App\Models\Order;
use App\Models\RegistryDrift;
use App\Models\Tld;
use App\Models\User;
use App\NameWatch\NameLookup;
use App\Payments\Gateways;
use App\Providers\DemoServiceProvider;
use App\Registry\BackendManager;
use App\Registry\Data\RegisterRequest;
use App\Registry\Dynadot\DynadotBackend;
use App\Settings\SettingsRepository;
use App\Storefront\CartManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
 * A demo (P76): the whole shop with a registry, a way to pay and a mailbox that are made up. Nothing may get out of it, nobody
 * may take it for real, and a shop that somebody runs may never become one.
 */

/**
 * The app as somebody has it who tries it on one server, without a domain.
 */
function asDemo(bool $filled = true): void
{
    asAnotherShop('tests/Fixtures/demo-shop.conf');
    DemoServiceProvider::start(app());
    Http::preventStrayRequests();

    if ($filled) {
        test()->artisan('demo:start')->assertSuccessful();
    }
}

/**
 * Somebody who has just signed up, with their holder details filled in.
 *
 * @return array{0: User, 1: Account, 2: Contact}
 */
function demoVisitor(): array
{
    $user = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);
    test()->actingAs($user);

    return [$user, $account, Contact::factory()->for($account)->create(['postal_code' => '00100', 'is_default' => true])];
}

/**
 * Orders one domain through the site's own search, cart and checkout, and stops where the payment starts.
 */
function demoOrder(User $user, Account $account, Contact $contact, string $name, string $ending = 'com'): Order
{
    Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', "{$name}.{$ending}")->call('search')->call('resolve')->call('toggle', "{$name}.{$ending}");
    $cart = app(CartManager::class)->current();
    expect($cart?->items()->pluck('domain_name')->all())->toBe(["{$name}.{$ending}"]);

    return app(Checkout::class)->place($account, $user, $cart, $contact, ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], PaymentGateway::Demo);
}

it('is off in a shop that somebody runs, and nothing of it can be reached', function () {
    storefrontCatalogue();

    expect(Demo::on())->toBeFalse()
        ->and(app(Gateways::class)->has(PaymentGateway::Demo))->toBeFalse()
        ->and(app(Gateways::class)->has(PaymentGateway::PayPal))->toBeTrue()
        ->and(app(BackendManager::class)->for(RegistryBackend::Dynadot))->toBeInstanceOf(DynadotBackend::class);

    $this->get('/en')->assertOk()->assertDontSee('This is a demo.');
    $this->get('/en/demo')->assertNotFound();
    $this->get('/en/demo/emails')->assertNotFound();
    $this->artisan('demo:start')->assertFailed();
    $this->artisan('demo:end', ['--yes' => true])->expectsOutputToContain('No demo has run here')->assertFailed();
});

it('is never on in production, whatever the hosts file says', function () {
    $before = $_SERVER['APP_ENV'] ?? null;
    $_SERVER['APP_ENV'] = 'production';

    try {
        asAnotherShop('tests/Fixtures/demo-shop.conf');
        expect(config('northname.demo.on'))->toBeFalse();
    } finally {
        $_SERVER['APP_ENV'] = $before;
    }

    // And if the configuration were wrong all the same:
    config(['northname.demo.on' => true]);
    app()->detectEnvironment(fn (): string => 'production');
    DemoServiceProvider::start(app());

    expect(Demo::on())->toBeFalse()
        ->and(app(Gateways::class)->has(PaymentGateway::Demo))->toBeFalse()
        ->and(app(BackendManager::class)->for(RegistryBackend::Dynadot))->toBeInstanceOf(DynadotBackend::class)
        ->and(app(DemoShop::class)->cannotStart())->toContain('production')
        ->and(app(DemoShop::class)->cannotEnd())->toContain('production');
    $this->get('/en/demo')->assertNotFound();
});

it('starts only in an empty shop', function () {
    asDemo(filled: false);
    Order::factory()->create();

    $this->artisan('demo:start')->expectsOutputToContain('This shop has domains or orders')->assertFailed();
    expect(DemoRegistry::isInUse())->toBeFalse();
});

it('takes the place of every registry and every way to pay, whatever Settings holds', function () {
    asDemo();
    $settings = app(SettingsRepository::class);

    foreach (['paypal_client_id' => 'id', 'paypal_client_secret' => 'secret', 'bank_account_name' => 'Shop', 'bank_iban' => 'FI21 1234 5600 0007 85', 'bank_bic' => 'NDEAFIHH'] as $key => $value) {
        $settings->set('payments', $key, $value, null, str_contains($key, 'secret'));
    }

    foreach (RegistryBackend::cases() as $backend) {
        expect(app(BackendManager::class)->for($backend))->toBeInstanceOf(DemoRegistry::class);
    }

    expect(app(PaymentMethods::class)->available())->toBe(['demo' => 'Test payment']);
});

it('sells a domain from the search to the registration, and keeps the emails for its mailbox', function () {
    asDemo();
    $this->post('/register', ['name' => 'Maija', 'email' => 'maija@example.org', 'password' => 'a-long-password-123', 'password_confirmation' => 'a-long-password-123']);

    // The link that confirms the address is only in the mailbox, as it would be for a customer.
    $confirm = DemoEmail::query()->where('recipient', 'maija@example.org')->sole();
    preg_match('~href="([^"]*/email/verify/[^"]+)"~', (string) $confirm->html, $link);
    $this->get(html_entity_decode($link[1] ?? '/no-link'))->assertRedirect();
    $user = User::query()->where('email', 'maija@example.org')->sole();
    expect($user->hasVerifiedEmail())->toBeTrue();

    $account = $user->accounts()->sole();
    $contact = Contact::factory()->for($account)->create(['postal_code' => '00100', 'is_default' => true]);
    $this->actingAs($user);
    $order = demoOrder($user, $account, $contact, 'my-first-name');
    $request = $order->paymentRequests()->sole();

    $this->get(route('payments.demo.show', $request->uuid))->assertOk()->assertSee('Test payment')->assertSee('All of it arrives');
    $this->post(route('payments.demo.pay', $request->uuid), ['arrives' => 'all'])
        ->assertRedirect(route('account.orders.show', $order->uuid))
        ->assertSessionHas('status', 'Thank you, your payment arrived.');

    $domain = Domain::query()->where('name', 'my-first-name.com')->sole();

    expect($order->refresh()->status)->toBe(OrderStatus::Completed)
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and(app(DemoRegistry::class)->info('my-first-name.com')->expiresAt?->toDateString())->toBe($domain->expires_at?->toDateString())
        ->and(DemoEmail::query()->where('recipient', 'maija@example.org')->count())->toBeGreaterThan(2)
        ->and(MailLog::query()->where('recipient', 'maija@example.org')->where('status', '!=', MailStatus::Logged->value)->count())->toBe(0);

    // Paying twice pays nothing twice.
    $this->post(route('payments.demo.pay', $request->uuid), ['arrives' => 'all'])->assertSessionHas('status', 'This order is no longer waiting for payment.');
    expect($account->refresh()->creditBalanceCents())->toBe(0);
});

it('lets a payment arrive in part, or not at all', function () {
    asDemo();
    [$user, $account, $contact] = demoVisitor();
    $order = demoOrder($user, $account, $contact, 'half-paid');
    $pay = route('payments.demo.pay', $order->paymentRequests()->sole()->uuid);

    $this->post($pay, ['arrives' => 'nothing'])->assertSessionHas('status', 'Nothing arrived. You can try again.');
    $this->post($pay, ['arrives' => 'half'])->assertSessionHas('status', 'Part of the payment arrived. Please pay the rest.');
    expect($order->refresh()->status)->toBe(OrderStatus::PendingPayment);
    $this->post($pay, ['arrives' => 'all'])->assertSessionHas('status', 'Thank you, your payment arrived.');
    expect($order->refresh()->status)->toBe(OrderStatus::Completed);
});

it('shows a payment to nobody else', function () {
    asDemo();
    [$user, $account, $contact] = demoVisitor();
    $request = demoOrder($user, $account, $contact, 'not-yours')->paymentRequests()->sole();
    demoVisitor();

    $this->get(route('payments.demo.show', $request->uuid))->assertNotFound();
    $this->post(route('payments.demo.pay', $request->uuid), ['arrives' => 'all'])->assertNotFound();
});

it('turns down a name with "refused" in it, and gives the money back as credit', function () {
    asDemo();
    [$user, $account, $contact] = demoVisitor();
    $order = demoOrder($user, $account, $contact, 'please-refused');
    $this->post(route('payments.demo.pay', $order->paymentRequests()->sole()->uuid), ['arrives' => 'all']);

    expect($order->items()->sole()->status)->toBe(OrderItemStatus::Failed)
        ->and($account->refresh()->creditBalanceCents())->toBe($order->total_cents);
});

it('has names that belong to somebody else, which can be moved here', function () {
    asDemo();
    $answers = app(DemoRegistry::class)->check(['pizza.com', 'ab.com', 'my-pizza.com', 'demo-bakery.com']);
    expect(array_map(fn ($answer): bool => $answer->available, $answers))->toBe(['pizza.com' => false, 'ab.com' => false, 'my-pizza.com' => true, 'demo-bakery.com' => false]);

    [$user, $account, $contact] = demoVisitor();
    $com = Tld::query()->where('name', 'com')->sole();

    foreach (['pizza.com' => 'wrong-code', 'hotel.com' => DemoRegistry::TRANSFER_CODE] as $name => $code) {
        app(CartManager::class)->addTransfer($com, $name, 1399, 1, $code);
    }

    $cart = app(CartManager::class)->current();
    $order = app(Checkout::class)->place($account, $user, $cart, $contact, ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], PaymentGateway::Demo);
    $this->post(route('payments.demo.pay', $order->paymentRequests()->sole()->uuid), ['arrives' => 'all']);

    expect(Domain::query()->where('name', 'hotel.com')->sole()->status)->toBe(DomainStatus::TransferPending);

    $this->artisan('demo:tick')->assertSuccessful();

    expect(Domain::query()->where('name', 'hotel.com')->sole()->status)->toBe(DomainStatus::Active)
        ->and($order->items()->where('domain_name', 'pizza.com')->sole()->status)->toBe(OrderItemStatus::Failed);
});

it('remembers its domains from one request to the next, and forgets nothing when it refuses', function () {
    asDemo(filled: false);
    (new DemoRegistry)->register(new RegisterRequest('kept.com', 2, registrantContacts()));
    $expires = (new DemoRegistry)->info('kept.com')->expiresAt;

    expect($expires?->isAfter(now()->addMonths(23)))->toBeTrue()
        ->and(fn () => (new DemoRegistry)->register(new RegisterRequest('kept.com', 1, registrantContacts())))->toThrow('not available')
        ->and((new DemoRegistry)->renew('kept.com', 1, $expires)->expiresAt?->toDateString())->toBe($expires->addYear()->toDateString());

    (new DemoRegistry)->setLock('kept.com', true);
    expect((new DemoRegistry)->info('kept.com')->transferLocked)->toBeTrue();
});

it('has a customer whose domains are in every state, and can be renewed and restored', function () {
    asDemo();
    $this->artisan('demo:start')->assertSuccessful();
    $user = User::query()->where('email', DemoShop::CUSTOMER)->sole();
    $domains = Domain::query()->where('account_id', $user->accounts()->sole()->id)->pluck('status', 'name')->all();

    expect($domains)->toEqual([
        'demo-bakery.com' => DomainStatus::Active, 'demo-cabin.fi' => DomainStatus::Active,
        'demo-harbour.net' => DomainStatus::Expired, 'demo-kite.org' => DomainStatus::Redemption,
    ]);

    $this->post('/login', ['email' => DemoShop::CUSTOMER, 'password' => DemoShop::PASSWORD]);
    $this->assertAuthenticatedAs($user);
    $this->get('/account/domains')->assertOk()->assertSee('demo-kite.org');

    // The nightly check with the registry finds nothing to tell anybody about.
    $this->artisan('registry:reconcile')->assertSuccessful();
    expect(RegistryDrift::query()->count())->toBe(0);

    $registry = app(DemoRegistry::class);
    $expiry = fn (string $name): CarbonImmutable => CarbonImmutable::parse(Domain::query()->where('name', $name)->sole()->expires_at);
    expect($registry->renew('demo-harbour.net', 1, $expiry('demo-harbour.net'))->expiresAt?->isFuture())->toBeTrue()
        ->and($registry->restore('demo-kite.org', $expiry('demo-kite.org'))->expiresAt?->isFuture())->toBeTrue();
});

it('holds nobody’s order for the fraud checks, however often somebody tries it with the same details', function () {
    asDemo();

    foreach (['first-try', 'second-try'] as $name) {
        [$user, $account] = demoVisitor();
        $contact = Contact::factory()->for($account)->create(['first_name' => 'Same', 'last_name' => 'Person', 'phone' => '+358401234567', 'address_line1' => 'Example Street 3', 'postal_code' => '00100']);
        $order = demoOrder($user, $account, $contact, $name);
        $this->post(route('payments.demo.pay', $order->paymentRequests()->sole()->uuid), ['arrives' => 'all']);

        expect($order->refresh()->status)->toBe(OrderStatus::Completed, $name);
    }
});

it('says on every page, in every email and on every document that it is a demo', function () {
    asDemo();

    foreach (['/en', '/en/prices', '/en/cart', '/login', '/register', '/en/demo', '/en/demo/emails', '/en/terms', '/en/tools', '/en/developers'] as $page) {
        $this->get($page)->assertOk()->assertSee('This is a demo.');
    }

    $this->get('/fi')->assertSee('Tämä on demo.');
    $this->get('/sv')->assertSee('Det här är en demo.');
    $this->get('/admin/login')->assertOk()->assertSee('This is a demo.');
    $this->get('/robots.txt')->assertSee("Disallow: /\n", false);

    [$user, $account, $contact] = demoVisitor();
    $order = demoOrder($user, $account, $contact, 'says-so');
    $this->post(route('payments.demo.pay', $order->paymentRequests()->sole()->uuid), ['arrives' => 'all']);
    $this->get('/account')->assertOk()->assertSee('This is a demo.');

    $email = DemoEmail::query()->where('recipient', $user->email)->latest('id')->firstOrFail();
    expect($email->html)->toContain('This email comes from a demo.')
        ->and(view('billing.invoice', ['invoice' => $order->invoices()->sole(), 'logo' => '', 'fonts' => ''])->render())->toContain('This is no invoice');
});

it('shows its emails as they are, with links that open around them', function () {
    asDemo(filled: false);
    $email = DemoEmail::query()->create(['recipient' => 'a@example.org', 'subject' => '<b>Hello</b>', 'html' => '<html><head><title>x</title></head><body>"Hi" <a href="https://example.org/" target="_blank">there</a></body></html>', 'attachments' => ['terms.pdf']]);

    $this->get('/en/demo/emails')->assertOk()->assertSee('<b>Hello</b>')->assertDontSee('<b>Hello</b>', false);
    $page = (string) $this->get("/en/demo/emails/{$email->id}")->assertOk()->assertSee('terms.pdf')->getContent();
    preg_match('/srcdoc="([^"]*)"/', $page, $frame);

    expect(html_entity_decode($frame[1] ?? ''))->toContain('<head><base target="_top">')->toContain('"Hi" <a href="https://example.org/" target="_top">there</a>')
        ->and($page)->toContain('sandbox="allow-top-navigation-by-user-activation"');

    $this->travel(31)->days();
    $this->artisan('demo:tick')->assertSuccessful();
    expect(DemoEmail::query()->count())->toBe(0);
});

it('asks nobody outside about its domains', function () {
    asDemo();
    $domain = Domain::query()->where('name', 'demo-bakery.com')->sole();

    expect(array_column(app(HealthChecks::class)->run($domain)->findings ?? [], 'code'))->toContain('check.demo')
        ->and(app(NameLookup::class)->look(Tld::query()->where('name', 'com')->sole(), ['pizza.com' => false]))->toHaveKey('pizza.com');
});

it('knows that one server answers for both nameservers, and that without a domain there is nothing to certify', function () {
    asDemo(filled: false);

    expect(config('northname.dns.nameserver_addresses'))->toBe(['192.0.2.10'])
        ->and(config('northname.monitoring.nameservers'))->toBe(['ns1.northname.test' => ['192.0.2.10']])
        ->and(config('northname.monitoring.websites'))->toBe(['http://staging.northname.test/up' => ['127.0.0.1']])
        ->and(config('northname.own_renewals.domains'))->toBe([])
        ->and(config('northname.own_renewals.tls_hosts'))->toBe([])
        ->and(config('northname.own_renewals.dnssec_zones'))->toBe([])
        ->and(config('northname.node_api.in_use'))->toBeFalse();
});
