<?php

use App\Checkout\NewOrders;
use App\Livewire\ClientArea\TransferIn;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CheckoutPage;
use App\Livewire\Storefront\DomainSearch;
use App\Models\CartItem;
use App\Models\Tld;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use App\Storefront\CartManager;
use Livewire\Livewire;

/*
 * P56: a shop that closes takes no orders for new domains any more, and goes on renewing the ones its customers have.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    [$this->user, $this->account, $this->domain] = clientAreaDomain($this->registry);
    app(SettingsRepository::class)->set('billing', 'new_orders', false, null);
});

it('sells nothing new, and says so where somebody would order', function () {
    Livewire::test(DomainSearch::class)->set('query', 'uusi-nimi')->call('search')->call('resolve')
        ->assertSee(NewOrders::closedText())
        ->assertSee('uusi-nimi')
        ->assertDontSeeHtml('wire:click="toggle(')
        ->call('toggle', 'uusi-nimi.com');
    expect(CartItem::query()->count())->toBe(0);

    // What was in a cart already stays there, and can't be ordered.
    $this->actingAs($this->user);
    app(CartManager::class)->add(Tld::query()->where('name', 'com')->sole(), 'uusi-nimi.com', 1599);
    Livewire::test(CartPage::class)->assertSee('uusi-nimi.com')->assertSee(NewOrders::closedText())->assertDontSee(route('checkout'));
    $this->get('/en/checkout')->assertOk()->assertSee(NewOrders::closedText())->assertDontSeeLivewire(CheckoutPage::class);

    Livewire::test(TransferIn::class)->assertSee(NewOrders::closedText())->assertDontSeeHtml('<form')
        ->set('list', 'toinen.com aB3-xY7')->call('takeOver')->assertSet('problem', NewOrders::closedText());
    expect(CartItem::query()->count())->toBe(1);
});
