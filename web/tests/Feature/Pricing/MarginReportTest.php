<?php

use App\Enums\OrderItemType;
use App\Enums\PriceAction;
use App\Enums\RoundingMode;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\PriceRule;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Pricing\MarginAlerts;
use App\Pricing\MarginReport;
use App\Pricing\MarginRow;
use App\Pricing\PriceSnapshot;

function pricedTld(string $name, int $costCents): Tld
{
    $tld = Tld::factory()->create(['name' => $name]);
    TldCost::factory()->for($tld)->create(['action' => PriceAction::Register, 'years' => 1, 'cost_cents' => $costCents]);

    return $tld;
}

it('reports the margin of every priced period', function () {
    pricedTld('one', 1000);
    PriceRule::create(['markup_percent_bp' => 5000, 'is_active' => true]);

    $rows = app(MarginReport::class)->rows();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->tld)->toBe('one')
        ->and($rows[0]->action)->toBe(PriceAction::Register)
        ->and($rows[0]->priceCents)->toBe(1500)
        ->and($rows[0]->marginCents)->toBe(500)
        ->and($rows[0]->marginShare)->toBeGreaterThan(0.33)
        ->and($rows[0]->problem)->toBe(MarginRow::OK)
        ->and(app(MarginReport::class)->problems())->toBe([]);
});

it('flags endings with no rule, a thin margin, or a price below cost', function () {
    $noRule = pricedTld('norule', 1000);
    $thin = pricedTld('thin', 1000);
    $losing = pricedTld('losing', 1000);

    // 1 % markup leaves 10 cents of a 10,10 € price: under the 10 % the report expects.
    PriceRule::create(['tld_id' => $thin->id, 'markup_percent_bp' => 100, 'rounding' => RoundingMode::None, 'is_active' => true]);
    PriceRule::create(['tld_id' => $losing->id, 'markup_fixed_cents' => -200, 'rounding' => RoundingMode::None, 'is_active' => true]);

    $problems = collect(app(MarginReport::class)->problems())->keyBy('tld');

    expect($problems->keys()->sort()->values()->all())->toBe(['losing', 'norule', 'thin'])
        ->and($problems['norule']->problem)->toBe(MarginRow::NO_RULE)
        ->and($problems['norule']->priceCents)->toBeNull()
        ->and($problems['thin']->problem)->toBe(MarginRow::THIN)
        ->and($problems['thin']->marginCents)->toBe(10)
        ->and($problems['losing']->problem)->toBe(MarginRow::NEGATIVE)
        ->and($noRule->name)->toBe('norule');
});

it('keeps a price that meets the rule minimum out of the warnings', function () {
    $tld = pricedTld('ok', 1000);
    PriceRule::create(['markup_percent_bp' => 100, 'minimum_margin_cents' => 300, 'is_active' => true]);

    $rows = app(MarginReport::class)->rows();

    expect($rows[0]->priceCents)->toBe(1300)
        ->and($rows[0]->problem)->toBe(MarginRow::OK)
        ->and($tld->name)->toBe('ok');
});

it('leaves inactive endings out of the report', function () {
    $tld = pricedTld('paused', 1000);
    $tld->update(['is_active' => false]);
    PriceRule::create(['markup_percent_bp' => 2000, 'is_active' => true]);

    expect(app(MarginReport::class)->rows())->toBe([]);
});

it('warns staff when an ending would be sold below cost', function () {
    $staff = User::factory()->staff()->create();
    $tld = pricedTld('losing', 1000);
    PriceRule::create(['tld_id' => $tld->id, 'markup_fixed_cents' => -200, 'is_active' => true]);

    $this->artisan('pricing:check-margins')->assertSuccessful();

    expect($staff->notifications()->count())->toBe(1)
        ->and((string) json_encode($staff->notifications()->first()?->data))->toContain('below cost')
        ->and(AuditLog::query()->where('event', 'pricing.margin_problem')->count())->toBe(1);
});

it('stays quiet when every ending is priced properly', function () {
    $staff = User::factory()->staff()->create();
    pricedTld('fine', 1000);
    PriceRule::create(['markup_percent_bp' => 3000, 'is_active' => true]);

    $this->artisan('pricing:check-margins')->assertSuccessful();

    expect($staff->notifications()->count())->toBe(0)
        ->and(app(MarginAlerts::class)->check())->toBe([]);
});

it('prices a cart item for today and notices a change since it was added', function () {
    $tld = pricedTld('kori', 1000);
    PriceRule::create(['markup_percent_bp' => 5000, 'is_active' => true]);
    $cart = Cart::create(['session_id' => 'test', 'expires_at' => now()->addDay()]);
    $item = $cart->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => $tld->id,
        'domain_name' => 'nimi.kori',
        'years' => 1,
        'price_cents' => 1200,
        'currency' => 'EUR',
    ]);

    $snapshot = app(PriceSnapshot::class);

    expect($snapshot->forCartItem($item)?->priceCents)->toBe(1500)
        ->and($snapshot->forCartItem($item)?->costCents)->toBe(1000)
        ->and($snapshot->hasChanged($item))->toBeTrue();

    $item->update(['price_cents' => 1500]);

    expect($snapshot->hasChanged($item->fresh()))->toBeFalse();
});

it('audits every catalogue change, whoever makes it', function () {
    $tld = Tld::factory()->create(['name' => 'audit']);
    $tld->update(['is_active' => false]);
    TldCost::factory()->for($tld)->create(['action' => PriceAction::Register, 'years' => 1, 'cost_cents' => 1000]);
    PriceRule::create(['markup_percent_bp' => 1000, 'is_active' => true])->delete();

    $events = AuditLog::query()->where('event', 'like', 'catalogue.%')->pluck('event')->all();

    expect($events)->toContain('catalogue.Tld_created', 'catalogue.Tld_updated', 'catalogue.TldCost_created', 'catalogue.PriceRule_created', 'catalogue.PriceRule_deleted')
        ->and(AuditLog::query()->where('event', 'catalogue.Tld_updated')->sole()->context['keys'] ?? [])->toBe(['is_active']);
});
