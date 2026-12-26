<?php

use App\Livewire\Storefront\DomainSearch;
use App\Registry\BackendManager;
use Livewire\Livewire;

beforeEach(function () {
    $this->registry = app(BackendManager::class)->fake();
});

it('lists every active ending with its availability and price', function () {
    storefrontCatalogue();
    $this->registry->taken('varattu.fi');

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', ' Varattu ')
        ->call('search')
        // The endings appear first and their answers follow (P29); one round is enough for the fake registry.
        ->call('resolve');

    $results = $component->get('results');

    expect(array_column($results, 'domain'))->toBe(['varattu.fi', 'varattu.ax', 'varattu.com'])
        ->and(array_column($results, 'status'))->toBe(['taken', 'available', 'available'])
        ->and(array_column($results, 'price_cents'))->toBe([null, 2599, 1199])
        ->and(array_column($results, 'direct'))->toBe([true, true, false])
        ->and($component->get('message'))->toBe('2 of 3 endings available for “varattu”.');

    $component->assertSee('€25.99')->assertSee('Taken')->assertSee('Add');
});

it('puts the ending that was typed first', function () {
    storefrontCatalogue();

    $results = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'https://www.nimi.com/path')
        ->call('search')
        ->call('resolve')
        ->get('results');

    expect(array_column($results, 'domain'))->toBe(['nimi.com', 'nimi.fi', 'nimi.ax']);
});

it('offers å, ä and ö only for endings that support them, and stores the ASCII name', function () {
    storefrontCatalogue();

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'pääkaupunki')
        ->call('search')
        // The endings appear first and their answers follow (P29); one round is enough for the fake registry.
        ->call('resolve');

    $results = $component->get('results');

    expect($results)->toHaveCount(1)
        ->and($results[0]['tld'])->toBe('fi')
        ->and($results[0]['domain'])->toStartWith('xn--')
        ->and($results[0]['label'])->toBe('pääkaupunki')
        ->and($component->get('message'))->toContain('å, ä or ö');
});

it('rejects names that cannot be domains', function (string $query) {
    storefrontCatalogue();

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', $query)->call('search');

    expect($component->get('error'))->toBeTrue()
        ->and($component->get('results'))->toBe([])
        ->and($component->get('message'))->toContain('2 to 63 characters');
})->with(['-huono', 'x', 'huono_nimi', 'ä-', '']);

it('says "try later" when a registry cannot be asked', function () {
    storefrontCatalogue();
    app()->instance(BackendManager::class, new BackendManager(app()));

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', 'tuntematon')->call('search')->call('resolve');

    expect(array_column($component->get('results'), 'status'))->toBe(['unknown', 'unknown', 'unknown'])
        ->and($component->get('message'))->toContain('could not be checked');

    $component->assertSee('Try later');
});

it('offers no price before a markup rule is active', function () {
    storefrontCatalogue(priced: false);

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', 'hinnaton')->call('search')->call('resolve');

    expect(array_column($component->get('results'), 'price_cents'))->toBe([null, null, null]);

    $component->assertSee('Price soon')->assertDontSee('>Add<', false);
});

it('speaks the language of the page', function () {
    storefrontCatalogue();
    $this->registry->taken('varattu.fi');

    Livewire::test(DomainSearch::class, ['locale' => 'fi'])
        ->set('query', 'varattu')
        ->call('search')
        ->call('resolve')
        ->assertSee('Varattu')
        ->assertSee('25,99')
        ->assertSee('Nimelle ”varattu” vapaana 2 / 3 päätettä.');
});

it('limits how often one visitor can search', function () {
    storefrontCatalogue();
    $component = Livewire::test(DomainSearch::class, ['locale' => 'en']);

    foreach (range(1, config()->integer('northname.storefront.searches_per_minute')) as $number) {
        $component->set('query', 'nimi'.$number)->call('search');
    }

    $component->set('query', 'viimeinen')->call('search');

    expect($component->get('error'))->toBeTrue()
        ->and($component->get('message'))->toBe('Too many searches. Please wait a minute.');
});
