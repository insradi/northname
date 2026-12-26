<?php

use App\Checkout\Checkout;
use App\Checkout\CheckoutProblem;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainRenewals;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\NameWatch;
use App\Models\Order;
use App\Models\Tld;
use App\Models\TldCost;
use App\Monitoring\Checks\WatchedNames;
use App\NameWatch\NameWatches;
use App\NameWatch\WatchRun;
use App\Portfolio\TransferList;
use App\Pricing\MarginReport;
use App\Pricing\MarginRow;
use App\Pricing\PriceQuoter;
use App\Registry\BackendManager;
use App\Storefront\CartRows;
use App\Tools\Whois\WhoisTool;
use Livewire\Livewire;

/*
 * P73: an ending whose registry gives out no new names, as OVH has done with .ovh. For a while such names were offered, and the search
 * said "Try later" for ever. Now nobody can find, price, watch or order a new one anywhere, while the names there are go on as before:
 * renewed, and moved here.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->over = Tld::factory()->create(['name' => 'ovh', 'backend' => RegistryBackend::Ovh, 'new_registrations' => false]);

    foreach ([PriceAction::Register, PriceAction::Renew, PriceAction::Transfer] as $action) {
        TldCost::factory()->for($this->over)->create(['action' => $action, 'years' => 1, 'cost_cents' => 299]);
    }
});

it('has a price for keeping such a name and for moving it here, and none for a new one', function () {
    $prices = app(PriceQuoter::class);

    expect($prices->quote($this->over, PriceAction::Register, 1))->toBeNull()
        ->and($prices->quotes($this->over, PriceAction::Register))->toBe([])
        ->and($prices->quote($this->over, PriceAction::Renew, 1)?->priceCents)->toBe(399)
        ->and($prices->quote($this->over, PriceAction::Transfer, 1)?->priceCents)->toBe(399);

    // A price that isn't there on purpose is nothing to warn staff of.
    $rows = array_values(array_filter(app(MarginReport::class)->rows(), fn (MarginRow $row): bool => $row->tld === 'ovh'));
    expect(array_map(fn (MarginRow $row): PriceAction => $row->action, $rows))->toEqualCanonicalizing([PriceAction::Renew, PriceAction::Transfer])
        ->and(app(MarginReport::class)->problems())->toBe([]);

    $this->over->update(['new_registrations' => true]);
    expect($prices->quote($this->over, PriceAction::Register, 1)?->priceCents)->toBe(399);
});

it('leaves it out of the search, and tells whoever typed it', function () {
    $search = Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', 'nimi.ovh')->call('search')->call('resolve')
        ->assertSee('No new names are given out under .ovh any more.')
        ->assertDontSee('Try later');

    expect(array_column($search->get('results'), 'domain'))->toBe(['nimi.fi', 'nimi.ax', 'nimi.com'])
        ->and($search->get('message'))->toBe('3 of 3 endings available for “nimi”.');

    $search->set('query', 'nimi.com')->call('search')->assertDontSee('No new names are given out');
    $search->set('query', 'nimi.ovh')->call('search')->set('query', '-')->call('search')->assertDontSee('No new names are given out');

    // One that isn't sold at all is no news.
    $this->over->update(['is_active' => false]);
    $search->set('query', 'nimi.ovh')->call('search')->assertDontSee('No new names are given out');
});

it('takes no order for one that waited in a cart', function () {
    [$user, $account] = clientAreaDomain($this->registry);
    $cart = Cart::query()->create(['account_id' => $account->id]);
    $cart->items()->create(['type' => OrderItemType::Register, 'tld_id' => $this->over->id, 'domain_name' => 'vanha.ovh', 'years' => 1, 'price_cents' => 399, 'currency' => 'EUR']);
    $holder = Contact::factory()->for($account)->create();

    expect(app(CartRows::class)->lines($cart)[0]['quote'])->toBeNull()
        ->and(fn () => app(Checkout::class)->place($account, $user, $cart, $holder, ['our_terms', 'ovh_terms', 'start_now'], PaymentGateway::AccountCredit))->toThrow(CheckoutProblem::class)
        ->and(Order::query()->exists())->toBeFalse();
});

it('renews such a domain and moves it here as before', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry, 'oma.ovh');
    $this->actingAs($user);

    expect(app(DomainRenewals::class)->options($domain))->not->toBe([])
        ->and(app(TransferList::class)->toCart('toinen.ovh KOODI-1', $account)['added'])->toBe(['toinen.ovh'])
        ->and(Cart::query()->sole()->items()->sole()->type)->toBe(OrderItemType::Transfer);
});

it('has nobody wait for a name that can’t become free', function () {
    [$user, $account] = clientAreaDomain($this->registry);

    expect(fn () => app(NameWatches::class)->add($account, $user, 'jokin.ovh'))->toThrow(ClientAreaProblem::class, '.ovh');

    // One watched since before is left alone, like one of an ending that is no longer sold.
    NameWatch::factory()->for($account)->create(['tld_id' => $this->over->id, 'domain' => 'jokin.ovh', 'next_look_at' => now()->subHour(), 'looked_at' => now()->subWeek()]);
    expect(WatchRun::due()->count())->toBe(0)
        ->and(app(WatchedNames::class)->applies())->toBeFalse()
        ->and(app(WhoisTool::class)->look('jokin.ovh')->sold)->toBeFalse();
});

it('keeps it on the price list, and gives it no page', function () {
    $this->get('/en/prices?q=ovh')->assertOk()->assertSeeInOrder(['.ovh', '–', '€3.99', '€3.99'])->assertDontSee('/en/domains/ovh');
    $this->get('/en/domains/ovh')->assertNotFound();
    expect($this->get('/sitemap.xml')->content())->not->toContain('/domains/ovh');
});
