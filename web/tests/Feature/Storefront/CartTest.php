<?php

use App\Enums\AccountRole;
use App\Enums\OrderItemType;
use App\Livewire\Storefront\CartCounter;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Account;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Tld;
use App\Models\User;
use App\Registry\BackendManager;
use Livewire\Livewire;

function customerWithAccount(): User
{
    $user = User::factory()->create();
    Account::factory()->create()->users()->attach($user, ['role' => AccountRole::Owner->value]);

    return $user;
}

function cartItemFor(User $user, string $domain, int $priceCents): CartItem
{
    $account = $user->accounts()->sole();
    $cart = Cart::query()->firstOrCreate(['account_id' => $account->id]);

    return $cart->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => Tld::query()->where('name', 'ax')->sole()->id,
        'domain_name' => $domain,
        'years' => 1,
        'price_cents' => $priceCents,
        'currency' => 'EUR',
    ]);
}

beforeEach(function () {
    $this->registry = app(BackendManager::class)->fake();
    storefrontCatalogue();
});

it('adds an available domain at the price shown, and takes it out again', function () {
    $search = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'kori')
        ->call('search')
        // A name can only be added once its answer has arrived (P29).
        ->call('resolve')
        ->call('toggle', 'kori.ax')
        ->assertDispatched('cart-updated');

    $item = CartItem::query()->sole();

    expect($item->domain_name)->toBe('kori.ax')
        ->and($item->price_cents)->toBe(2599)
        ->and($item->type)->toBe(OrderItemType::Register)
        ->and($item->years)->toBe(1)
        ->and($search->get('inCart'))->toBe(['kori.ax']);

    Livewire::test(CartCounter::class, ['locale' => 'en'])->assertSet('count', 1)->assertSee('1');

    $search->call('toggle', 'kori.ax');

    expect(CartItem::query()->count())->toBe(0);
});

it('never adds a taken domain or one without a price', function () {
    $this->registry->taken('varattu.fi');

    Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'varattu')
        ->call('search')
        ->call('toggle', 'varattu.fi')
        ->call('toggle', 'jotainmuuta.fi');

    expect(CartItem::query()->count())->toBe(0);
});

it('moves a guest cart into the customer account at sign-in', function () {
    $guest = Cart::create(['session_id' => 'guest-session', 'expires_at' => now()->addDay()]);
    $guest->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => Tld::query()->where('name', 'ax')->sole()->id,
        'domain_name' => 'vieras.ax',
        'years' => 1,
        'price_cents' => 2599,
        'currency' => 'EUR',
    ]);
    $user = customerWithAccount();

    $this->withSession(['cart_id' => $guest->id])
        ->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('/account');

    $cart = Cart::query()->where('account_id', $user->accounts()->sole()->id)->sole();

    expect($cart->items()->pluck('domain_name')->all())->toBe(['vieras.ax'])
        ->and(Cart::query()->find($guest->id))->toBeNull();
});

it('shows the cart in the customer language, with the price as it is today', function () {
    $user = customerWithAccount();
    $item = cartItemFor($user, 'vieras.ax', 1000);
    $this->actingAs($user);

    $page = Livewire::test(CartPage::class, ['locale' => 'sv'])
        ->assertSee('vieras.ax')
        ->assertSee('25,99')
        ->assertSee('Priset har ändrats');

    $page->call('remove', $item->id)->assertDispatched('cart-updated')->assertSee('Din varukorg är tom.');

    expect(CartItem::query()->count())->toBe(0);
});

it('shows an empty cart page in every language', function () {
    $this->get('/fi/cart')->assertOk()->assertSee('Ostoskorisi on tyhjä.');
    $this->get('/en/cart')->assertOk()->assertSee('Your cart is empty.');
});
