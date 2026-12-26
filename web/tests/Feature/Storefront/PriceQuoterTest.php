<?php

use App\Enums\PriceAction;
use App\Enums\RoundingMode;
use App\Models\PriceRule;
use App\Models\Tld;
use App\Models\TldCost;
use App\Pricing\PriceQuoter;

function tldWithCost(string $name, int $costCents, PriceAction $action = PriceAction::Register): Tld
{
    $tld = Tld::factory()->create(['name' => $name]);
    TldCost::factory()->for($tld)->create(['action' => $action, 'years' => 1, 'cost_cents' => $costCents]);

    return $tld;
}

it('refuses to price anything before a markup rule is active', function () {
    $tld = tldWithCost('test', 1000);
    PriceRule::create(['markup_percent_bp' => 2000, 'is_active' => false]);

    expect(app(PriceQuoter::class)->quote($tld, PriceAction::Register, 1))->toBeNull()
        ->and(app(PriceQuoter::class)->quotes($tld, PriceAction::Register))->toBe([]);
});

it('has no price without a known cost', function () {
    $tld = tldWithCost('test', 1000);
    PriceRule::create(['markup_percent_bp' => 2000, 'is_active' => true]);

    expect(app(PriceQuoter::class)->quote($tld, PriceAction::Register, 5))->toBeNull()
        ->and(app(PriceQuoter::class)->quote($tld, PriceAction::Transfer, 1))->toBeNull();
});

it('adds the markup, keeps the minimum margin and rounds up', function (int $bp, int $fixed, int $margin, RoundingMode $rounding, int $expected) {
    $tld = tldWithCost('test', 1200);
    PriceRule::create([
        'markup_percent_bp' => $bp,
        'markup_fixed_cents' => $fixed,
        'minimum_margin_cents' => $margin,
        'rounding' => $rounding,
        'is_active' => true,
    ]);

    $quote = app(PriceQuoter::class)->quote($tld, PriceAction::Register, 1);

    expect($quote?->priceCents)->toBe($expected)
        ->and($quote?->costCents)->toBe(1200)
        ->and($quote?->marginCents())->toBe($expected - 1200);
})->with([
    'percentage' => [2500, 0, 0, RoundingMode::None, 1500],
    'percentage and fixed' => [2500, 150, 0, RoundingMode::None, 1650],
    'minimum margin wins' => [500, 0, 800, RoundingMode::None, 2000],
    'rounded to .99' => [2500, 0, 0, RoundingMode::EndsIn99, 1599],
    'rounded to whole euros' => [2500, 0, 0, RoundingMode::WholeEuro, 1500],
    'rounded up to whole euros' => [2600, 0, 0, RoundingMode::WholeEuro, 1600],
]);

it('uses the most specific active rule', function () {
    $tld = tldWithCost('test', 1000);
    PriceRule::create(['markup_percent_bp' => 1000, 'is_active' => true]);
    PriceRule::create(['action' => PriceAction::Register, 'markup_percent_bp' => 2000, 'is_active' => true]);
    PriceRule::create(['tld_id' => $tld->id, 'markup_percent_bp' => 3000, 'is_active' => true]);
    PriceRule::create(['tld_id' => $tld->id, 'action' => PriceAction::Register, 'markup_percent_bp' => 4000, 'is_active' => true]);

    expect(app(PriceQuoter::class)->quote($tld, PriceAction::Register, 1)?->priceCents)->toBe(1400);
});

it('prefers a higher priority among equally specific rules', function () {
    $tld = tldWithCost('test', 1000);
    PriceRule::create(['markup_percent_bp' => 1000, 'priority' => 0, 'is_active' => true]);
    PriceRule::create(['markup_percent_bp' => 5000, 'priority' => 10, 'is_active' => true]);

    expect(app(PriceQuoter::class)->quote($tld, PriceAction::Register, 1)?->priceCents)->toBe(1500);
});

it('prices every period a cost exists for', function () {
    $tld = Tld::factory()->fi()->create();
    foreach ([1 => 1200, 3 => 3600, 5 => 6000] as $years => $cost) {
        TldCost::factory()->for($tld)->create(['action' => PriceAction::Register, 'years' => $years, 'cost_cents' => $cost]);
    }
    PriceRule::create(['markup_percent_bp' => 2500, 'is_active' => true]);

    $quotes = app(PriceQuoter::class)->quotes($tld, PriceAction::Register);

    expect(array_keys($quotes))->toBe([1, 3, 5])
        ->and($quotes[3]->priceCents)->toBe(4500)
        ->and($quotes[3]->years)->toBe(3)
        ->and($quotes[3]->perYearCents())->toBe(1500)
        ->and($quotes[5]->marginShare())->toBeGreaterThan(0.19);
});
