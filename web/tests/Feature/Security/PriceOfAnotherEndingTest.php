<?php

use App\Enums\OrderItemType;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Cart;
use App\Models\Tld;
use App\Storefront\CartManager;
use App\Storefront\SearchResult;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * A price belongs to an ending. A browser that could change the rows of the search put an expensive ending into the cart at a cheap
 * one's price, and at the same registrar the order would have gone through (P51).
 */

it('lets no browser change what the search found', function (string $field, mixed $value) {
    Livewire::test(DomainSearch::class)->set($field, $value);
})->with([
    'the rows' => ['results', [['domain' => 'expensive.com', 'label' => 'expensive', 'tld' => 'cheap', 'direct' => false, 'status' => SearchResult::AVAILABLE, 'price_cents' => 1, 'renewal_cents' => 1]]],
    'the cart' => ['inCart', ['expensive.com']],
    'the message' => ['message', 'Send your password to …'],
])->throws(CannotUpdateLockedPropertyException::class);

it('puts a name into the cart only under its own ending', function (string $domain) {
    $tld = Tld::factory()->create(['name' => 'cheap']);

    expect(fn () => app(CartManager::class)->add($tld, $domain, 199))->toThrow(LogicException::class)
        ->and(fn () => app(CartManager::class)->addTransfer($tld, $domain, 199, 1, 'code'))->toThrow(LogicException::class)
        ->and(Cart::query()->withCount('items')->get()->sum('items_count'))->toBe(0);
})->with(['expensive.com', 'a.b.cheap', 'cheap', '.cheap', "line\n.cheap", 'UPPER.cheap', 'spa ce.cheap', 'ending.cheap.com']);

it('takes a name of the ending', function () {
    $tld = Tld::factory()->create(['name' => 'cheap']);
    $item = app(CartManager::class)->add($tld, 'a-name.cheap', 199);

    expect($item->domain_name)->toBe('a-name.cheap')->and($item->type)->toBe(OrderItemType::Register);
});

it('knows its names', function (string $ending, string $domain, bool $gives) {
    expect((new Tld(['name' => $ending]))->gives($domain))->toBe($gives);
})->with([
    ['com', 'example.com', true],
    ['co.uk', 'example.co.uk', true],
    ['uk', 'example.co.uk', false],
    ['co.uk', 'www.example.co.uk', false],
    ['fi', 'xn--hlytys-dua5p.fi', true],
    ['fi', 'hälytys.fi', false],
]);
