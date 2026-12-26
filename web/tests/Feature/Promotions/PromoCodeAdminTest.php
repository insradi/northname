<?php

use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\PriceAction;
use App\Enums\PromoCodeState;
use App\Enums\StaffRole;
use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Pages\MarginReportPage;
use App\Filament\Resources\Domains\Pages\ViewDomain;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Models\User;
use App\Promotions\PromoLoss;
use App\Promotions\PromoLosses;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * P71: staff make promo codes in Admin → Catalogue → Promo codes, and hear of those that sell below cost.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

/**
 * One domain in an order the code took something off, and the domain if it has been registered.
 */
function usedCode(PromoCode $code, OrderItemStatus $status = OrderItemStatus::Completed): OrderItem
{
    $order = Order::factory()->create(['subtotal_cents' => 959, 'total_cents' => 959, 'discount_cents' => 240, 'paid_at' => now()]);
    $com = Tld::query()->where('name', 'com')->sole();
    $item = OrderItem::factory()->for($order)->for($com)->create(['type' => OrderItemType::Register, 'domain_name' => 'kauppa.com', 'amount_cents' => 959, 'discount_cents' => 240, 'status' => $status]);
    $item->discounts()->create(['promo_code_id' => $code->id, 'code' => $code->code, 'amount_cents' => 240, 'is_kept' => false]);

    return $item;
}

it('makes a code that takes so many per cent off', function () {
    Livewire::test(CreatePromoCode::class)
        ->assertFormSet(['kind' => 'percent', 'every_year' => 0, 'actions' => ['register'], 'is_active' => true])
        ->fillForm(['code' => 'spring-26', 'note' => 'The spring letter', 'percent_bp' => '12.5', 'every_year' => 1, 'actions' => ['register', 'renew'], 'endings' => ['com', 'fi'], 'most_uses_each' => 1, 'combines' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $code = PromoCode::query()->sole();
    $audit = AuditLog::query()->where('event', 'catalogue.PromoCode_created')->sole();

    expect($code->only(['code', 'note', 'percent_bp', 'amount_cents', 'every_year', 'actions', 'endings', 'most_uses', 'most_uses_each', 'combines', 'is_active']))->toBe([
        'code' => 'SPRING-26', 'note' => 'The spring letter', 'percent_bp' => 1250, 'amount_cents' => null, 'every_year' => true, 'actions' => ['register', 'renew'], 'endings' => ['com', 'fi'],
        'most_uses' => null, 'most_uses_each' => 1, 'combines' => true, 'is_active' => true,
    ])
        ->and($audit->user_id)->toBe($this->staff->id)
        ->and($audit->context['name'] ?? null)->toBe('SPRING-26');

    Livewire::test(ListPromoCodes::class)->assertCanSeeTableRecords([$code])
        ->assertSee('12.5% off every year, renewals too')
        ->assertSee('new domains, renewals · .com, .fi');
});

it('makes a code that takes an amount off, and refuses what can’t be one', function () {
    $form = fn (array $data) => Livewire::test(CreatePromoCode::class)->fillForm(['code' => 'KOLME', ...$data])->call('create');

    $form(['kind' => 'amount', 'amount_cents' => '3.00'])->assertHasNoFormErrors();
    expect(PromoCode::query()->sole()->only(['percent_bp', 'amount_cents', 'every_year', 'endings']))->toBe(['percent_bp' => null, 'amount_cents' => 300, 'every_year' => false, 'endings' => null]);

    // The same one in small letters, one nobody could type, too much, nothing at all, and one for nothing.
    $form(['code' => 'kolme', 'percent_bp' => '10'])->assertHasFormErrors(['code']);
    $form(['code' => 'ÄÄKKÖSET', 'percent_bp' => '10'])->assertHasFormErrors(['code']);
    $form(['code' => 'LIIKAA', 'percent_bp' => '101'])->assertHasFormErrors(['percent_bp']);
    $form(['code' => 'TYHJA', 'percent_bp' => null])->assertHasFormErrors(['percent_bp']);
    $form(['code' => 'EIMIHIN', 'percent_bp' => '10', 'actions' => []])->assertHasFormErrors(['actions']);
    $form(['code' => 'AIKA', 'percent_bp' => '10', 'starts_at' => '2027-02-01 00:00', 'ends_at' => '2027-01-01 00:00'])->assertHasFormErrors(['ends_at']);
    expect(PromoCode::query()->count())->toBe(1);
});

it('keeps what a code gives once somebody has used it, and lets the rest change', function () {
    $code = PromoCode::factory()->create(['code' => 'SPRING']);
    $unused = PromoCode::factory()->create();
    usedCode($code);

    Livewire::test(EditPromoCode::class, ['record' => $code->getRouteKey()])
        ->assertFormFieldDisabled('code')
        ->assertFormFieldDisabled('percent_bp')
        ->assertFormFieldDisabled('every_year')
        ->assertFormFieldDisabled('combines')
        ->assertSee('Somebody has used it, so what it gives stays as it is.')
        ->fillForm(['note' => 'Over', 'is_active' => false, 'most_uses' => 100, 'endings' => ['com']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($code->refresh()->only(['code', 'percent_bp', 'every_year', 'combines', 'note', 'is_active', 'most_uses', 'endings']))->toBe([
        'code' => 'SPRING', 'percent_bp' => 2000, 'every_year' => false, 'combines' => false, 'note' => 'Over', 'is_active' => false, 'most_uses' => 100, 'endings' => ['com'],
    ])
        ->and($code->state())->toBe(PromoCodeState::Off);

    // Not by any other way either.
    foreach (['code' => 'SUMMER', 'percent_bp' => 5000, 'amount_cents' => 1, 'every_year' => true, 'combines' => true] as $key => $value) {
        expect(fn () => $code->fresh()?->update([$key => $value]))->toThrow(LogicException::class, 'SPRING has been used');
    }

    // One that an order has stays; one that nobody used may go.
    Livewire::test(ListPromoCodes::class)
        ->assertTableActionHidden('delete', $code)
        ->callTableAction('delete', $unused)
        ->assertHasNoTableActionErrors();
    expect(PromoCode::query()->pluck('code')->all())->toBe(['SPRING']);
});

it('lets only owners make and change codes', function () {
    $code = PromoCode::factory()->create();

    foreach ([StaffRole::Support, StaffRole::Finance, StaffRole::ReadOnly] as $role) {
        $this->actingAs(User::factory()->staff($role)->withAppAuthentication()->create());
        $this->get(PromoCodeResource::getUrl('index'))->assertOk()->assertSee($code->code);
        $this->get(PromoCodeResource::getUrl('create'))->assertForbidden();
        $this->get(PromoCodeResource::getUrl('edit', ['record' => $code]))->assertForbidden();
        Livewire::test(ListPromoCodes::class)->assertActionHidden('create')->assertTableActionHidden('edit', $code)->assertTableActionHidden('delete', $code);
    }
});

it('shows on an order what its codes took off, and on a domain what it keeps', function () {
    $code = PromoCode::factory()->create(['code' => 'FOREVER', 'every_year' => true]);
    $item = usedCode($code);
    $domain = Domain::factory()->for(Tld::query()->where('name', 'com')->sole())->create(['name' => 'kauppa.com', 'unicode_name' => 'kauppa.com']);

    Livewire::test(ViewDomain::class, ['record' => $domain->getRouteKey()])->assertDontSee('Discount on renewals');
    $domain->promoCodes()->attach($code);
    Livewire::test(ViewDomain::class, ['record' => $domain->getRouteKey()])->assertSee('Discount on renewals')->assertSee('FOREVER: 20% off every year, renewals too');

    Livewire::test(ViewOrder::class, ['record' => $item->order()->firstOrFail()->getRouteKey()])
        ->assertSee('Taken off by promo codes')
        ->assertSee('FOREVER: €2.40 off');
});

it('finds where codes sell below cost', function () {
    // .com 11,99 € costs 9 €, .fi 15,99 € costs 12 €, .ax 25,99 € costs 20 €.
    $small = PromoCode::factory()->create(['code' => 'SMALL', 'percent_bp' => 1000]);
    expect(app(PromoLosses::class)->find())->toBe([]);

    PromoCode::factory()->create(['code' => 'BIG', 'percent_bp' => 5000, 'endings' => ['com', 'fi'], 'actions' => ['register', 'renew']]);
    PromoCode::factory()->create(['code' => 'OVER', 'percent_bp' => 9000, 'ends_at' => now()->subDay()]);
    PromoCode::factory()->create(['code' => 'OFF', 'percent_bp' => 9000, 'is_active' => false]);
    // Alone neither goes below cost for .ax; together they do.
    PromoCode::factory()->create(['code' => 'ONE', 'percent_bp' => null, 'amount_cents' => 400, 'endings' => ['ax'], 'combines' => true, 'starts_at' => now()->addWeek()]);
    PromoCode::factory()->create(['code' => 'TWO', 'percent_bp' => null, 'amount_cents' => 400, 'endings' => ['ax'], 'combines' => true]);

    $found = array_map(fn (PromoLoss $loss): array => [$loss->codes, $loss->ending, $loss->action, $loss->marginCents()], app(PromoLosses::class)->find());

    expect($found)->toEqualCanonicalizing([
        ['BIG', 'fi', PriceAction::Register, 799 - 1200],
        ['BIG', 'fi', PriceAction::Renew, 799 - 1200],
        ['BIG', 'com', PriceAction::Register, 599 - 900],
        ['BIG', 'com', PriceAction::Renew, 599 - 900],
        ['ONE, TWO', 'ax', PriceAction::Register, 1799 - 2000],
    ])
        // The largest loss first.
        ->and($found[0][3])->toBe(-401)
        ->and(app(PromoLosses::class)->find([$small]))->toBe([]);
});

it('tells staff every day about codes that sell below cost, and at once when one is saved', function () {
    Livewire::test(CreatePromoCode::class)
        ->fillForm(['code' => 'HALF', 'percent_bp' => '50', 'endings' => ['com']])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('This code sells below cost');

    $this->artisan('pricing:check-margins')->assertSuccessful();
    $news = (string) json_encode($this->staff->notifications()->first()?->data, JSON_UNESCAPED_UNICODE);

    expect($news)->toContain('Promo codes sell below cost')->toContain('.com register with HALF (€3.01 below cost)')
        ->and(AuditLog::query()->where('event', 'pricing.margin_problem')->latest('id')->first()?->context)->toMatchArray(['problems' => 1, 'losing_money' => 0, 'promo_codes' => 1])
        ->and(app(DashboardFigures::class)->margins())->toMatchArray(['problems' => 1, 'losing' => 0, 'promo' => 1]);

    Livewire::test(MarginReportPage::class)->assertOk()->assertSee('Promo codes sell 1 time(s) below cost')->assertSee('HALF');

    // An ending whose regular price is below cost is worse, and named first.
    $rule = PriceRule::create(['tld_id' => Tld::query()->where('name', 'ax')->sole()->id, 'markup_fixed_cents' => -200, 'is_active' => true]);
    $this->staff->notifications()->delete();
    $this->artisan('pricing:check-margins')->assertSuccessful();
    expect((string) json_encode($this->staff->notifications()->first()?->data, JSON_UNESCAPED_UNICODE))->toContain('Some endings would be sold below cost')->toContain('".ax ')
        ->and(app(DashboardFigures::class)->margins())->toMatchArray(['problems' => 3, 'losing' => 2, 'promo' => 1]);
    $rule->delete();

    // Switched off, it costs nothing any more, and nobody hears of it.
    PromoCode::query()->sole()->update(['is_active' => false]);
    $this->staff->notifications()->delete();
    $this->artisan('pricing:check-margins')->assertSuccessful();
    expect($this->staff->notifications()->count())->toBe(0);
    Livewire::test(MarginReportPage::class)->assertDontSee('Promo codes sell');
});
