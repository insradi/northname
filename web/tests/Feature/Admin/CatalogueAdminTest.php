<?php

use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Enums\RoundingMode;
use App\Filament\Pages\MarginReportPage;
use App\Filament\Resources\PriceRules\Pages\CreatePriceRule;
use App\Filament\Resources\TldCosts\Pages\EditTldCost;
use App\Filament\Resources\Tlds\Pages\CreateTld;
use App\Filament\Resources\Tlds\Pages\EditTld;
use App\Models\AuditLog;
use App\Models\PriceRule;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('opens the catalogue screens for staff', function (string $path) {
    $this->get($path)->assertOk();
})->with(['/admin/tlds', '/admin/tld-costs', '/admin/price-rules', '/admin/margin-report']);

it('keeps customers out of the catalogue screens', function () {
    $this->actingAs(User::factory()->create())->get('/admin/tlds')->assertForbidden();
});

it('creates an ending, and audits who did it', function () {
    Livewire::test(CreateTld::class)
        ->fillForm([
            'name' => 'SE',
            'backend' => RegistryBackend::Dynadot->value,
            'is_active' => true,
            'allowed_years' => ['1', '2', '10'],
            'supports_idn' => true,
            'idn_characters' => 'åäö',
            'supports_dnssec' => true,
            'grace_period_days' => 30,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $tld = Tld::query()->sole();
    $audit = AuditLog::query()->where('event', 'catalogue.Tld_created')->sole();

    expect($tld->name)->toBe('se')
        ->and($tld->backend)->toBe(RegistryBackend::Dynadot)
        ->and($tld->allowed_years)->toBe([1, 2, 10])
        ->and($tld->supports_idn)->toBeTrue()
        ->and($audit->user_id)->toBe($this->staff->id)
        ->and($audit->context['name'] ?? null)->toBe('se');
});

it('closes an ending to new names without ending the renewals of those there are', function () {
    $tld = Tld::factory()->create(['name' => 'ovh', 'backend' => RegistryBackend::Ovh]);

    Livewire::test(EditTld::class, ['record' => $tld->getRouteKey()])
        ->assertFormSet(['is_active' => true, 'new_registrations' => true])
        ->fillForm(['new_registrations' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tld->refresh())->is_active->toBeTrue()->new_registrations->toBeFalse()
        ->and($tld->isOpen())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'catalogue.Tld_updated')->sole()->context['keys'] ?? [])->toBe(['new_registrations']);
});

it('refuses an ending name that is not a domain ending', function () {
    Livewire::test(CreateTld::class)
        ->fillForm(['name' => 'Not an ending!', 'backend' => 'dynadot', 'allowed_years' => ['1']])
        ->call('create')
        ->assertHasFormErrors(['name']);

    expect(Tld::query()->count())->toBe(0);
});

it('takes wholesale costs in euros and stores them in cents', function () {
    $tld = Tld::factory()->fi()->create();
    $cost = TldCost::factory()->for($tld)->create(['action' => PriceAction::Register, 'years' => 1, 'cost_cents' => 1200]);

    Livewire::test(EditTldCost::class, ['record' => $cost->getRouteKey()])
        ->assertFormSet(['cost_cents' => '12.00'])
        ->fillForm(['cost_cents' => '13.50'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($cost->fresh()?->cost_cents)->toBe(1350)
        ->and(AuditLog::query()->where('event', 'catalogue.TldCost_updated')->exists())->toBeTrue();
});

it('takes a markup in percent and stores it in basis points, which prices the storefront', function () {
    $tld = Tld::factory()->fi()->create();
    TldCost::factory()->for($tld)->create(['action' => PriceAction::Register, 'years' => 1, 'cost_cents' => 1200]);

    Livewire::test(CreatePriceRule::class)
        ->fillForm([
            'markup_percent_bp' => '25.00',
            'markup_fixed_cents' => '0.00',
            'minimum_margin_cents' => '2.00',
            'rounding' => RoundingMode::EndsIn99->value,
            'priority' => 0,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = PriceRule::query()->sole();

    expect($rule->markup_percent_bp)->toBe(2500)
        ->and($rule->minimum_margin_cents)->toBe(200)
        ->and($rule->tld_id)->toBeNull()
        ->and($rule->is_active)->toBeTrue();

    $this->get('/en')->assertOk()->assertSee('€15.99');
});

it('shows margins and flags the ones that need attention', function () {
    $healthy = Tld::factory()->create(['name' => 'good']);
    TldCost::factory()->for($healthy)->create(['action' => PriceAction::Register, 'years' => 1, 'cost_cents' => 1000]);
    $losing = Tld::factory()->create(['name' => 'bad']);
    TldCost::factory()->for($losing)->create(['action' => PriceAction::Register, 'years' => 1, 'cost_cents' => 1000]);

    PriceRule::create(['markup_percent_bp' => 3000, 'is_active' => true]);
    PriceRule::create(['tld_id' => $losing->id, 'markup_fixed_cents' => -300, 'is_active' => true]);

    Livewire::test(MarginReportPage::class)
        ->assertOk()
        ->assertSee('.good')
        ->assertSee('.bad')
        ->assertSee('At or below cost')
        ->assertSee('1 of 2 priced periods need attention.');
});
