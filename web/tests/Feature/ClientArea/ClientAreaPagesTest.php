<?php

use App\ClientArea\CurrentAccount;
use App\Enums\AccountRole;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Livewire\Storefront\CheckoutPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Domain;
use App\Models\Order;
use App\Models\Tld;
use App\Models\User;
use App\Registry\BackendManager;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

// The team page asks for the password first (P51).
beforeEach(fn () => $this->withSession(['auth.password_confirmed_at' => time()]));

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

it('shows every client-area page in the storefront design', function (string $route) {
    [$user] = clientAreaDomain($this->registry);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route($route))
        ->assertOk()
        ->assertSee('<header class="top">', false)
        ->assertSee('class="account-nav"', false)
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('/build/assets/storefront-', false)
        ->assertDontSee('/build/assets/app-', false);
})->with([
    'account', 'account.domains', 'account.orders', 'account.credit', 'account.invoices', 'account.profile',
    'account.team', 'account.billing', 'account.security', 'account.holders', 'account.privacy', 'account.support',
    'account.support.create', 'account.watched-names',
]);

it('shows the sign-in pages in the storefront design', function (string $path, bool $signedIn) {
    $user = User::factory()->unverified()->create();

    $request = $signedIn ? $this->actingAs($user) : $this->withSession(['login.id' => $user->id]);

    $request->get($path)
        ->assertOk()
        ->assertSee('<header class="top">', false)
        ->assertSee('class="auth-card"', false)
        ->assertSee('/build/assets/storefront-', false)
        ->assertDontSee('/build/assets/app-', false);
})->with([
    'sign in' => ['/login', false],
    'register' => ['/register', false],
    'forgotten password' => ['/forgot-password', false],
    'new password' => ['/reset-password/token?email=aino%40example.com', false],
    'two-factor challenge' => ['/two-factor-challenge', false],
    'verify email' => ['/email/verify', true],
    'confirm password' => ['/user/confirm-password', true],
]);

it('shows what needs attention on the overview and in the navigation', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $domain->update(['expires_at' => now()->addDays(20)]);
    Order::factory()->for($account)->create(['user_id' => $user->id, 'status' => OrderStatus::PendingPayment, 'total_cents' => 1599]);

    $this->actingAs($user)->get(route('account'))
        ->assertOk()
        ->assertSee('Hello, '.$user->name)
        ->assertSee($user->email)
        ->assertSee('Expiring soon')
        ->assertSee('oma-nimi.com')
        ->assertSee('1<span class="visually-hidden"> need attention</span>', false)
        ->assertSee('1<span class="visually-hidden"> awaiting payment</span>', false);
});

it('lists, filters and searches the account’s domains', function () {
    [$user, $account] = clientAreaDomain($this->registry);
    Domain::factory()->create(['account_id' => $account->id, 'tld_id' => Tld::query()->where('name', 'fi')->sole()->id, 'name' => 'vanha.fi', 'unicode_name' => 'vanha.fi', 'status' => 'expired', 'expires_at' => now()->subDays(5)]);
    Domain::factory()->create(['account_id' => $account->id, 'tld_id' => Tld::query()->where('name', 'fi')->sole()->id, 'name' => 'poissa.fi', 'unicode_name' => 'poissa.fi', 'status' => 'transferred_out']);
    Domain::factory()->create(['name' => 'vieras.fi']);

    $this->actingAs($user)->get(route('account.domains'))
        ->assertOk()
        ->assertSee('oma-nimi.com')
        ->assertSee('vanha.fi')
        ->assertDontSee('poissa.fi')
        ->assertDontSee('vieras.fi');

    $this->actingAs($user)->get(route('account.domains', ['status' => 'expired']))
        ->assertSee('vanha.fi')
        ->assertDontSee('oma-nimi.com');

    $this->actingAs($user)->get(route('account.domains', ['status' => 'gone']))
        ->assertSee('poissa.fi')
        ->assertDontSee('vanha.fi');

    $this->actingAs($user)->get(route('account.domains', ['q' => 'OMA', 'status' => 'all']))
        ->assertSee('oma-nimi.com')
        ->assertDontSee('vanha.fi');
});

it('lists the account’s orders, or only those waiting for payment', function () {
    [$user, $account] = clientAreaDomain($this->registry);
    $paid = Order::factory()->for($account)->create(['user_id' => $user->id, 'status' => OrderStatus::Completed]);
    $waiting = Order::factory()->for($account)->create(['user_id' => $user->id, 'status' => OrderStatus::PendingPayment]);
    $other = Order::factory()->create();

    $this->actingAs($user)->get(route('account.orders'))
        ->assertOk()
        ->assertSee(route('account.orders.show', $paid->uuid), false)
        ->assertSee(route('account.orders.show', $waiting->uuid), false)
        ->assertDontSee(route('account.orders.show', $other->uuid), false);

    $this->actingAs($user)->get(route('account.orders', ['status' => 'waiting']))
        ->assertSee(route('account.orders.show', $waiting->uuid), false)
        ->assertDontSee(route('account.orders.show', $paid->uuid), false);
});

it('switches between the accounts a customer is in, and remembers the choice', function () {
    [$user, $own, $domain] = clientAreaDomain($this->registry);
    [, $team, $teamDomain] = clientAreaDomain($this->registry, 'tiimi.com');
    $team->users()->attach($user->id, ['role' => AccountRole::Technical->value]);

    // Their own account first, with a way to switch.
    $this->actingAs($user)->get(route('account.domains'))
        ->assertSee('oma-nimi.com')
        ->assertDontSee('tiimi.com')
        ->assertSee('Working in');

    $this->actingAs($user)->post(route('account.switch'), ['account' => $team->id])->assertRedirect(route('account'));

    $this->actingAs($user)->get(route('account.domains'))
        ->assertSee('tiimi.com')
        ->assertDontSee('oma-nimi.com');

    expect(app(CurrentAccount::class)->for($user)?->id)->toBe($team->id);

    // Opening a domain of the other account works too, and switches back to it.
    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertOk();

    expect(app(CurrentAccount::class)->for($user)?->id)->toBe($own->id);

    // An account the customer is not in can't be chosen.
    $this->actingAs($user)->post(route('account.switch'), ['account' => Account::factory()->create()->id])->assertNotFound();
    $this->actingAs($user)->get(route('account.domains.show', $teamDomain))->assertOk();
});

it('lets only owners and billing members spend the account’s money', function () {
    [$technical, $account] = clientAreaDomain($this->registry, role: AccountRole::Technical);

    $this->actingAs($technical)->get(route('account.credit'))
        ->assertOk()
        ->assertSee('Only the account’s owners and billing members can do this.');

    $this->actingAs($technical)->post(route('account.credit.store'), ['amount' => '25', 'gateway' => 'bank_transfer'])
        ->assertSessionHasErrors('amount');

    $this->actingAs($technical)->put(route('account.billing.update'), ['vat_id' => 'FI87654321'])
        ->assertSessionHasErrors('vat_id');

    $cart = Cart::query()->create(['account_id' => $account->id]);
    $cart->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => Tld::query()->where('name', 'com')->sole()->id,
        'domain_name' => 'tekninen.com',
        'years' => 1,
        'price_cents' => 1199,
        'currency' => 'EUR',
    ]);

    $this->actingAs($technical);

    Livewire::test(CheckoutPage::class, ['locale' => 'en'])
        ->call('place')
        ->assertSet('problem', 'Only the account’s owners and billing members can do this.');

    expect(Order::query()->count())->toBe(0)
        ->and($account->fresh()->vat_id)->toBeNull();
});

it('tells staff that customer pages are for customers, and points them to the admin panel', function (string $path) {
    $staff = User::factory()->staff()->create();

    $this->actingAs($staff)->get($path)
        ->assertForbidden()
        ->assertSee('Signed in as staff')
        ->assertSee($staff->email)
        ->assertSee('href="'.url('/admin').'"', false)
        ->assertSee('action="'.url('/logout').'"', false);

    // Nothing was set up for them on the way.
    expect($staff->accounts()->count())->toBe(0);
})->with(['/account', '/account/domains', '/account/orders', '/account/security', '/en/checkout']);

it('links staff to the admin panel from the storefront header, and customers to their account', function () {
    $this->actingAs(User::factory()->staff()->create())->get('/en')
        ->assertOk()
        ->assertSee('class="account-link" href="'.url('/admin').'"', false)
        ->assertDontSee('class="account-link" href="'.route('account').'"', false);

    [$customer] = clientAreaDomain($this->registry);

    $this->actingAs($customer)->get('/en')
        ->assertOk()
        ->assertSee('class="account-link" href="'.route('account').'"', false);
});

it('gives a customer who is in no account a new personal one', function () {
    $user = User::factory()->create(['name' => 'Aino Virtanen']);

    $this->actingAs($user)->get(route('account'))->assertOk();

    $account = $user->accounts()->sole();

    expect($account->name)->toBe('Aino Virtanen')
        ->and($user->roleIn($account))->toBe(AccountRole::Owner)
        ->and(AuditLog::query()->where('event', 'account.created')->count())->toBe(1);

    $this->actingAs($user)->get(route('account'))->assertOk();

    expect($user->accounts()->count())->toBe(1);
});
