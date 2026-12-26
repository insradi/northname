<?php

use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Filament\Resources\Tlds\Pages\ListTlds;
use App\Livewire\Storefront\DomainSearch;
use App\Models\AuditLog;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Registry\BackendManager;
use App\Registry\Dynadot\DynadotCatalogueImport;
use App\Registry\Fake\FakeBackend;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use App\Storefront\DomainSearchService;
use App\Storefront\SearchResult;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/*
 * P29: Northname offers every ending Dynadot sells, all active — several hundred. Dynadot answers one name a
 * second, so the search shows a page at a time and fills the answers in as they arrive.
 */

beforeEach(function () {
    app(SettingsRepository::class)->set('registries', 'dynadot_api_key', 'test-key', null, secret: true);
    app(SettingsRepository::class)->set('registries', 'dynadot_sandbox', true, null);
});

/**
 * Dynadot's paginated ending list, the shape `tld_price` really returns.
 *
 * @param  list<array<string, mixed>>  $endings
 */
function fakeDynadotEndings(array $endings): void
{
    Http::fake(fn (Request $request) => Http::response([
        'TldPriceResponse' => [
            'ResponseCode' => 0,
            'Status' => 'success',
            'Currency' => 'EUR',
            'TldPrice' => str_contains($request->url(), 'page_index=0') ? $endings : [],
        ],
    ]));
}

it('imports every ending Dynadot sells, active and with the facts it gives', function () {
    fakeDynadotEndings([
        ['Tld' => '.shop', 'IDN' => 'Yes', 'Privacy' => 'Yes', 'minDuration' => 1, 'maxDuration' => 10, 'GracePeriod' => ['Renew' => '30', 'Restore' => '30']],
        // A price where a yes should be is no yes: the switch would promise that it is free (P67).
        ['Tld' => '.xyz', 'IDN' => 'No', 'Privacy' => '10.00', 'minDuration' => 1, 'maxDuration' => 5, 'GracePeriod' => ['Renew' => '45']],
        ['Tld' => 'co.uk', 'IDN' => 'No', 'minDuration' => 1, 'maxDuration' => 2],
        ['Tld' => 'not a tld!', 'IDN' => 'No'],
    ]);

    $result = app(DynadotCatalogueImport::class)->run();

    expect($result['added'])->toBe(3)
        ->and($result['endings'])->toBe(['shop', 'xyz', 'co.uk']);

    $shop = Tld::query()->where('name', 'shop')->sole();

    expect($shop->is_active)->toBeTrue()
        ->and($shop->backend)->toBe(RegistryBackend::Dynadot)
        ->and($shop->supports_idn)->toBeTrue()
        ->and($shop->allowed_years)->toBe([1, 2, 3, 4, 5, 6, 7, 8, 9, 10])
        ->and($shop->getAttribute('grace_period_days'))->toBe(30)
        ->and($shop->getAttribute('redemption_period_days'))->toBe(30)
        ->and($shop->supports_privacy)->toBeTrue()
        ->and(Tld::query()->where('name', 'xyz')->sole()->supports_privacy)->toBeNull()
        // Nothing is sellable: importing hundreds of endings must never put anything on sale by accident.
        ->and($shop->costs()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'catalogue.dynadot_import')->exists())->toBeTrue();
});

it('leaves an ending that is already in the catalogue exactly as it is', function () {
    $existing = Tld::query()->create([
        'name' => 'shop',
        'backend' => RegistryBackend::Dynadot,
        'is_active' => false,
        'supports_idn' => false,
        'allowed_years' => [1, 2],
    ]);

    // .fi is ours, not Dynadot's; a listing from Dynadot must never take it over.
    $fi = Tld::factory()->fi()->create();

    fakeDynadotEndings([
        ['Tld' => '.shop', 'IDN' => 'Yes', 'minDuration' => 1, 'maxDuration' => 10, 'GracePeriod' => ['Renew' => '30']],
        ['Tld' => '.fi', 'IDN' => 'Yes', 'minDuration' => 1, 'maxDuration' => 5],
    ]);

    $result = app(DynadotCatalogueImport::class)->run();

    expect($result['added'])->toBe(0)
        ->and($existing->fresh()->is_active)->toBeFalse()
        ->and($existing->fresh()->supports_idn)->toBeFalse()
        ->and($existing->fresh()->allowed_years)->toBe([1, 2])
        // Only the fact it did not have yet was filled in.
        ->and($existing->fresh()->getAttribute('grace_period_days'))->toBe(30)
        ->and($fi->fresh()->backend)->toBe(RegistryBackend::FiEpp);
});

it('imports from the command line', function () {
    fakeDynadotEndings([['Tld' => '.shop', 'IDN' => 'No', 'minDuration' => 1, 'maxDuration' => 1]]);

    $this->artisan('dynadot:import-tlds')
        ->expectsOutputToContain('1 added')
        ->assertSuccessful();

    expect(Tld::query()->where('name', 'shop')->exists())->toBeTrue();
});

it('offers the import from the catalogue screen', function () {
    fakeDynadotEndings([['Tld' => '.shop', 'IDN' => 'No', 'minDuration' => 1, 'maxDuration' => 1]]);

    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListTlds::class)
        ->callAction('importDynadotEndings', ['sync_prices' => false])
        ->assertNotified();

    expect(Tld::query()->where('name', 'shop')->exists())->toBeTrue();
});

/**
 * A catalogue the size P29 creates: the three known endings plus enough others to need paging.
 */
function bigCatalogue(int $extra = 24): void
{
    storefrontCatalogue();

    foreach (range(1, $extra) as $index) {
        $tld = Tld::factory()->create(['name' => sprintf('e%02d', $index), 'backend' => RegistryBackend::Dynadot]);

        foreach ([PriceAction::Register, PriceAction::Renew] as $action) {
            TldCost::factory()->for($tld)->create(['action' => $action, 'years' => 1, 'cost_cents' => 900]);
        }
    }
}

it('shows one page of endings and says how many more there are', function () {
    bigCatalogue();
    app(BackendManager::class)->fake();

    $outcome = app(DomainSearchService::class)->search('sivuja');

    expect($outcome->results)->toHaveCount(config()->integer('northname.storefront.search_page_size'))
        ->and($outcome->hasMore)->toBeTrue()
        ->and($outcome->total)->toBe(27)
        // The endings Northname is the registrar for come first, whatever else is in the catalogue.
        ->and($outcome->results[0]->tld)->toBe('fi')
        ->and($outcome->results[1]->tld)->toBe('ax');
});

it('asks for the next page without repeating the first', function () {
    bigCatalogue();
    app(BackendManager::class)->fake();

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'sivuja')
        ->call('search')
        ->assertSet('hasMore', true);

    $first = array_column($component->get('results'), 'domain');

    // 27 endings, twelve at a time: two more pages, and then there is nothing left to ask for.
    $component->call('loadMore')->assertSet('hasMore', true);
    $component->call('loadMore')->assertSet('hasMore', false);

    $all = array_column($component->get('results'), 'domain');

    expect($all)->toHaveCount(27)
        ->and(array_slice($all, 0, 12))->toBe($first)
        ->and(array_unique($all))->toHaveCount(27);

    // Asking again when everything is shown does nothing.
    $component->call('loadMore');

    expect($component->get('results'))->toHaveCount(27);
});

/**
 * A registry that answers only a few names per request, the way Dynadot's one-a-second budget behaves.
 */
function slowBackend(int $perCall): FakeBackend
{
    $backend = new class extends FakeBackend
    {
        public int $perCall = 0;

        public function check(array $domains): array
        {
            return parent::check(array_slice($domains, 0, $this->perCall));
        }
    };

    $backend->perCall = $perCall;

    app(BackendManager::class)->fake($backend);

    return $backend;
}

it('shows an ending before its answer arrives, and fills it in afterwards', function () {
    bigCatalogue(9);
    slowBackend(4);

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'hitaasti')
        ->call('search');

    // The whole page is there at once, before a single registry has been asked.
    expect(array_column($component->get('results'), 'status'))->each->toBe(SearchResult::CHECKING)
        ->and($component->get('message'))->toContain('Checking');

    // Each round of asking fills in as many as the registries will answer.
    foreach (range(1, 5) as $ignored) {
        $component->call('resolve');
    }

    expect(array_column($component->get('results'), 'status'))->not->toContain(SearchResult::CHECKING)
        ->and($component->get('message'))->toContain('available for');
});

it('gives up and says "try later" rather than asking for ever', function () {
    bigCatalogue(9);
    slowBackend(0);

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'eivastaa')
        ->call('search');

    foreach (range(1, config()->integer('northname.storefront.search_max_polls') + 1) as $ignored) {
        $component->call('resolve');
    }

    expect(array_column($component->get('results'), 'status'))->not->toContain(SearchResult::CHECKING)
        ->and(array_column($component->get('results'), 'status'))->toContain(SearchResult::UNKNOWN)
        ->and($component->get('message'))->toContain('could not be checked');
});

it('says "try later" straight away when the registry refuses', function () {
    bigCatalogue(0);
    app(BackendManager::class)->fake()->failNext('check', RegistryError::retryable('rate_limited', 'Too many requests'));

    $outcome = app(DomainSearchService::class)->search('kiireinen');

    expect($outcome->unchecked)->toBeTrue()
        ->and(array_map(fn (SearchResult $r): string => $r->status, $outcome->results))->toContain(SearchResult::UNKNOWN);
});

it('keeps the rate limit on the more button, not just on searching', function () {
    bigCatalogue();
    app(BackendManager::class)->fake();

    $component = Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'rajattu')
        ->call('search')
        ->assertSet('hasMore', true);

    // Paging must not be a way round the limit: clicking "more" costs the same as searching.
    foreach (range(1, config()->integer('northname.storefront.searches_per_minute')) as $ignored) {
        RateLimiter::hit('domain-search:'.request()->ip(), 60);
    }

    $component->call('loadMore');

    expect($component->get('message'))->toContain('Too many searches')
        ->and($component->get('results'))->toBe([]);
});
