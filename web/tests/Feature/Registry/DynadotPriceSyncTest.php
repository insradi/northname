<?php

use App\Enums\CostSource;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Models\AuditLog;
use App\Models\PriceRule;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Node\Sleeper;
use App\Registry\Dynadot\DynadotPriceSync;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordingSleeper;

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->set('registries', 'dynadot_api_key', 'SANDBOX-KEY-1234567890', null, secret: true);
    $settings->set('registries', 'dynadot_sandbox', true, null);
    app()->instance(Sleeper::class, new RecordingSleeper);

    Http::fake(fn () => Http::response(dynadotFixture('tld_price')));
});

it('writes wholesale costs in euros for the endings we sell, and leaves the rest alone', function () {
    $com = Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot, 'allowed_years' => [1, 2]]);
    Tld::factory()->fi()->create();

    $result = app(DynadotPriceSync::class)->run();

    $register = $com->costs()->where('action', PriceAction::Register->value)->orderBy('years')->get();
    $restore = $com->costs()->where('action', PriceAction::Restore->value)->sole();

    expect($result['endings'])->toBe(1)
        ->and($register->pluck('cost_cents', 'years')->all())->toBe([1 => 950, 2 => 1900])
        ->and($register->first()?->source)->toBe(CostSource::DynadotSync)
        ->and($register->first()?->synced_at)->not->toBeNull()
        ->and($restore->cost_cents)->toBe(7800)
        ->and(Tld::query()->where('name', 'fi')->sole()->costs()->count())->toBe(0);
});

it('reports endings Dynadot does not offer', function () {
    Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot]);
    Tld::factory()->create(['name' => 'wtf', 'backend' => RegistryBackend::Dynadot]);

    $result = app(DynadotPriceSync::class)->run();

    expect($result['missing'])->toBe(['wtf'])
        ->and(AuditLog::query()->where('event', 'catalogue.dynadot_price_sync')->sole()->context['not_offered_by_dynadot'] ?? [])->toBe(['wtf']);
});

it('writes one audit entry for a whole sync, which says what changed', function () {
    $com = Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot, 'allowed_years' => [1, 2]]);

    app(DynadotPriceSync::class)->run();
    $com->costs()->where('action', PriceAction::Register->value)->where('years', 1)->update(['cost_cents' => 900]);
    app(DynadotPriceSync::class)->run();
    app(DynadotPriceSync::class)->run();

    $entries = AuditLog::query()->where('event', 'catalogue.dynadot_price_sync')->orderBy('id')->get()->pluck('context')->all();

    expect($entries)->toHaveCount(3)
        ->and($entries[0]['costs_changed'])->toBe($entries[0]['costs'])
        ->and($entries[0]['prices']['com']['register'])->toBe([null, 950])
        ->and($entries[1]['costs_changed'])->toBe(1)
        ->and($entries[1]['prices'])->toBe(['com' => ['register' => [900, 950]]])
        ->and($entries[2]['costs_changed'])->toBe(0)
        ->and($entries[2]['prices'])->toBe([])
        ->and(AuditLog::query()->where('event', 'like', 'catalogue.TldCost%')->exists())->toBeFalse();
});

it('audits a cost that changed, but not one that a sync only found again', function () {
    $cost = TldCost::factory()->create(['cost_cents' => 900]);

    $cost->update(['synced_at' => now()->addMinute()]);
    expect(AuditLog::query()->where('event', 'catalogue.TldCost_updated')->exists())->toBeFalse();

    $cost->update(['cost_cents' => 950, 'synced_at' => now()->addMinutes(2)]);
    expect(AuditLog::query()->where('event', 'catalogue.TldCost_updated')->sole()->context['keys'] ?? [])->toBe(['cost_cents', 'synced_at']);
});

it('fills in registry facts that are still unknown, without overwriting what staff set', function () {
    $com = Tld::factory()->create([
        'name' => 'com',
        'backend' => RegistryBackend::Dynadot,
        'allowed_years' => [],
        'grace_period_days' => null,
        'redemption_period_days' => null,
    ]);
    $org = Tld::factory()->create([
        'name' => 'org',
        'backend' => RegistryBackend::Dynadot,
        'allowed_years' => [1, 5],
        'grace_period_days' => 7,
    ]);

    app(DynadotPriceSync::class)->run();

    expect($com->fresh()?->grace_period_days)->toBe(30)
        ->and($com->fresh()?->redemption_period_days)->toBe(30)
        ->and($com->fresh()?->allowed_years)->toBe(range(1, 10))
        ->and($org->fresh()?->grace_period_days)->toBe(7)
        ->and($org->fresh()?->allowed_years)->toBe([1, 5]);
});

it('follows Dynadot’s word on which endings allow WHOIS privacy, with one audit entry for all (P67)', function () {
    $com = Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot, 'allowed_years' => [1], 'supports_privacy' => null]);
    $zone = Tld::factory()->create(['name' => 'zone', 'backend' => RegistryBackend::Dynadot, 'allowed_years' => [1], 'supports_privacy' => true]);
    // One that Dynadot doesn't list keeps what it had.
    $gone = Tld::factory()->create(['name' => 'wtf', 'backend' => RegistryBackend::Dynadot, 'supports_privacy' => true]);

    app(DynadotPriceSync::class)->run();
    app(DynadotPriceSync::class)->run();

    expect($com->refresh()->supports_privacy)->toBeTrue()
        ->and($zone->refresh()->supports_privacy)->toBeFalse()
        ->and($gone->refresh()->supports_privacy)->toBeTrue()
        ->and(AuditLog::query()->where('event', 'catalogue.dynadot_price_sync')->orderBy('id')->get()->pluck('context.privacy')->all())->toBe([['com' => true, 'zone' => false], []])
        ->and(AuditLog::query()->where('event', 'like', 'catalogue.Tld%')->where('created_at', '>', now()->addMinute())->exists())->toBeFalse();
});

it('checks margins straight after syncing, so a price rise is noticed the same night', function () {
    $staff = User::factory()->staff()->create();
    Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot, 'allowed_years' => [1]]);
    PriceRule::create(['markup_fixed_cents' => -100, 'is_active' => true]);

    $this->artisan('dynadot:sync-prices')->assertSuccessful();

    expect($staff->notifications()->count())->toBe(1)
        ->and((string) json_encode($staff->notifications()->first()?->data))->toContain('below cost');
});

it('does nothing when no ending uses Dynadot', function () {
    Tld::factory()->fi()->create();

    expect(app(DynadotPriceSync::class)->run())->toBe(['endings' => 0, 'costs' => 0, 'missing' => []]);

    Http::assertNothingSent();
});
