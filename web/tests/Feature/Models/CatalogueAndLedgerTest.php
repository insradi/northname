<?php

use App\Enums\LedgerEntryType;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Account;
use App\Models\LedgerEntry;
use App\Models\PriceRule;
use App\Models\Tld;
use Database\Seeders\CatalogueSeeder;
use Livewire\Livewire;

it('seeds .fi and .ax with their known costs, and is safe to run twice', function () {
    $this->seed(CatalogueSeeder::class);
    $this->seed(CatalogueSeeder::class);

    $fi = Tld::query()->where('name', 'fi')->firstOrFail();
    $ax = Tld::query()->where('name', 'ax')->firstOrFail();

    expect($fi->backend)->toBe(RegistryBackend::FiEpp)
        ->and($fi->allowed_years)->toBe([1, 2, 3, 4, 5])
        // Five years each to register and to renew; a transfer takes nothing and adds nothing (P66).
        ->and($fi->costs()->count())->toBe(11)
        ->and($fi->costs()->where('action', PriceAction::Transfer)->sole()->cost_cents)->toBe(0)
        ->and($fi->costs()->where('action', PriceAction::Register)->where('years', 3)->value('cost_cents'))->toBe(3600)
        ->and($ax->backend)->toBe(RegistryBackend::AxManual)
        ->and($ax->costs()->count())->toBe(7)
        ->and($ax->costs()->where('action', PriceAction::Register)->where('years', 5)->value('cost_cents'))->toBe(8500);

    // The law's expiry rules for both (P42): a month to renew an expired domain, and no redemption.
    foreach ([$fi, $ax] as $tld) {
        expect($tld->getAttribute('grace_period_days'))->toBe(30)
            ->and($tld->getAttribute('redemption_period_days'))->toBe(0);
    }
});

it('starts a new shop with nothing on sale that it can’t deliver', function (bool $registrar) {
    config(['northname.node_api.in_use' => $registrar]);
    $this->seed(CatalogueSeeder::class);

    // .fi only with a worker for it; .ax needs an agreement with its registry, and OVH gives out no new .ovh names.
    expect(Tld::query()->where('is_active', true)->pluck('name')->all())->toBe($registrar ? ['fi'] : [])
        ->and(Tld::query()->where('new_registrations', false)->pluck('name')->all())->toBe(['ovh']);

    $page = $this->get('/en')->assertOk();
    $registrar
        ? $page->assertSee('registers .fi directly with the registry.')->assertSee('.fi supports å, ä and ö.')
        : $page->assertSee('registers domains through established wholesale partners.')->assertDontSee('Registrar for')->assertDontSee('.fi supports')
            ->assertSee('Write a name, with its ending or without.')->assertSee('Prices will be published soon.')->assertDontSee('<table class="pricing">', false)->assertDontSee('All 0 endings');

    Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', 'esimerkki')->call('search')
        ->assertSee($registrar ? 'Checking 1 more ending' : 'No domain endings are available right now.');

    // What staff decide afterwards stays, whenever the seeder runs again.
    Tld::query()->whereIn('name', ['ax', 'ovh'])->update(['is_active' => true, 'new_registrations' => true]);
    Tld::query()->where('name', 'fi')->update(['is_active' => false]);
    $this->seed(CatalogueSeeder::class);
    expect(Tld::query()->where(Tld::OPEN)->orderBy('name')->pluck('name')->all())->toBe(['ax', 'ovh']);
})->with(['a registrar of .fi' => true, 'anybody else' => false]);

it('seeds the default price rule inactive, so nothing is sold at cost by accident', function () {
    $this->seed(CatalogueSeeder::class);

    $default = PriceRule::query()->whereNull('tld_id')->whereNull('action')->sole();

    expect($default->is_active)->toBeFalse()
        ->and($default->markup_percent_bp)->toBe(0);
});

it('keeps the credit ledger append-only and reads the balance from the newest entry', function () {
    $account = Account::factory()->create();

    LedgerEntry::create(['account_id' => $account->id, 'type' => LedgerEntryType::TopUp, 'amount_cents' => 5000, 'balance_after_cents' => 5000]);
    $use = LedgerEntry::create(['account_id' => $account->id, 'type' => LedgerEntryType::OrderPayment, 'amount_cents' => -1500, 'balance_after_cents' => 3500]);

    expect($account->creditBalanceCents())->toBe(3500)
        ->and(fn () => $use->update(['amount_cents' => 0]))->toThrow(LogicException::class)
        ->and(fn () => $use->delete())->toThrow(LogicException::class);
});
