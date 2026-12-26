<?php

use App\Models\User;
use Illuminate\Support\Str;

it('shows the storefront with catalogue prices in each language', function (string $locale, string $price, string $heading) {
    storefrontCatalogue();

    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($heading)
        ->assertSee($price)
        ->assertSee('.fi')
        ->assertSee('Northname');
})->with([
    ['en', '€15.99', 'Prices per year.'],
    ['fi', '15,99', 'Hinnat vuodessa.'],
    ['sv', '15,99', 'Priser per år.'],
]);

it('says prices are coming when no markup rule is active', function () {
    storefrontCatalogue(priced: false);

    $this->get('/en')->assertOk()->assertSee('Prices will be published soon.');
});

it('loads fonts from this server, not from a font CDN', function () {
    $this->get('/en')
        ->assertOk()
        ->assertDontSee('fonts.googleapis.com')
        ->assertDontSee('fonts.gstatic.com')
        ->assertDontSee('fonts.bunny.net');
});

it('has every link of the header in the menu of a phone too, the way to sign in above all', function (?string $who, string $way) {
    storefrontCatalogue();

    if ($who !== null) {
        $this->actingAs($who === 'staff' ? User::factory()->staff()->create() : User::factory()->create());
    }

    // On a phone the header has no room for them (P73). Whether each can be seen in one of the two is for the browser to say: check.mjs.
    $page = (string) $this->get('/en')->assertOk()->getContent();
    $header = Str::between($page, '<header', '</header>');
    [$beside, $menu] = explode('<details class="menu"', $header) + [1 => ''];

    foreach ([url($way), '/en#search', '/en#pricing', '/en#transfer', '/en/guides', '/en/tools', '/language/fi?', '/language/sv?'] as $link) {
        expect(substr_count($beside, $link))->toBe(1, $link)->and(substr_count($menu, $link))->toBe(1, $link);
    }

    expect($menu)->toContain('<span class="visually-hidden">Menu</span>');
})->with([[null, '/login'], ['customer', '/account'], ['staff', '/admin']]);

it('offers the search box and the cart on the storefront', function () {
    storefrontCatalogue();

    $this->get('/fi')
        ->assertOk()
        ->assertSee('Hae verkkotunnusta')
        ->assertSee('Ostoskori')
        ->assertSee('/fi/cart');
});
