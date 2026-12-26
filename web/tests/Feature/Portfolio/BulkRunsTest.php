<?php

use App\Billing\Ledger;
use App\Enums\AccountRole;
use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\DomainStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\RegistryOperationType;
use App\Livewire\ClientArea\BulkProgress;
use App\Livewire\ClientArea\OrderItems;
use App\Models\Account;
use App\Models\BulkRun;
use App\Models\BulkRunItem;
use App\Models\Contact;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PromoCode;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Notifications\ChangeDelayed;
use App\Notifications\OrderItemRefunded;
use App\Notifications\SecurityAlert;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Security\SecurityAlerts;
use App\Security\SecurityLinks;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * P66: one thing done to many domains. What can't be done to one of them is written beside it and stops none of the others.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
    [$this->owner, $this->account] = clientAreaDomain($this->registry, 'yksi.com');
});

/**
 * More domains in the test's account, each with a holder, and known to the registry.
 *
 * @param  array<string, mixed>  $attributes
 */
function another(string $name, array $attributes = []): Domain
{
    [$user, $elsewhere, $domain] = clientAreaDomain(test()->registry, $name);
    Contact::query()->whereIn('id', $domain->contacts()->pluck('contacts.id'))->update(['account_id' => test()->account->id]);
    $domain->update(['account_id' => test()->account->id] + $attributes);
    $elsewhere->users()->detach($user->id);
    $elsewhere->delete();

    return $domain->refresh();
}

function domainNamed(string $name): Domain
{
    return Domain::query()->where('name', $name)->sole();
}

/**
 * The domains ticked in the list and an action chosen, as the account's owner.
 *
 * @param  list<string>  $names
 */
function chooseFor(BulkAction $action, array $names, ?User $user = null): BulkRun
{
    test()->actingAs($user ?? test()->owner)->post(route('account.bulk.store'), ['action' => $action->value, 'domains' => $names])->assertSessionHasNoErrors();

    return BulkRun::query()->latest('id')->firstOrFail();
}

/**
 * @param  array<string, mixed>  $data
 */
function startRun(BulkRun $run, array $data = [], ?User $user = null): TestResponse
{
    return test()->actingAs($user ?? test()->owner)->post(route('account.bulk.start', $run), $data);
}

/**
 * What became of each domain of a run: its problem, "done", or the registry's part of it.
 *
 * @return array<string, string>
 */
function outcomes(BulkRun $run): array
{
    return $run->items()->with('registryOperation')->get()
        ->mapWithKeys(fn (BulkRunItem $item): array => [$item->domain_name => $item->problem ?? ($item->done_at !== null ? 'done' : (string) $item->registryOperation?->status->value)])
        ->all();
}

it('offers each member what they may do, and keeps the choice of domains', function () {
    another('kaksi.com');
    $billing = User::factory()->create();
    $technical = User::factory()->create();
    $this->account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);
    $this->account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($this->owner)->get(route('account.domains'))->assertOk()
        ->assertSee('name="domains[]" value="yksi.com"', false)
        ->assertSee('Renew them')->assertSee('Change their nameservers')->assertSee('Move them to another account');
    $this->actingAs($billing)->get(route('account.domains'))->assertSee('Renew them')->assertDontSee('Change their nameservers')->assertDontSee('Move them to another account');
    $this->actingAs($technical)->get(route('account.domains'))->assertSee('Change their nameservers')->assertDontSee('Renew them')->assertDontSee('Move domains here');

    // Somebody else's domain is not chosen, however it got into the form.
    clientAreaDomain($this->registry, 'muiden.com');
    $run = chooseFor(BulkAction::Lock, ['yksi.com', 'kaksi.com', 'muiden.com', 'ei-ole.com']);

    expect($run->status)->toBe(BulkRunStatus::Draft)
        ->and($run->account_id)->toBe($this->account->id)
        ->and($run->items()->pluck('domain_name')->all())->toBe(['kaksi.com', 'yksi.com']);

    // Nothing has happened yet.
    $this->get(route('account.bulk.show', $run))->assertOk()->assertSee('Lock 2 domains')->assertSee('kaksi.com');
    expect(RegistryOperation::query()->count())->toBe(0);

    $this->actingAs($billing)->post(route('account.bulk.store'), ['action' => 'lock', 'domains' => ['yksi.com']])
        ->assertSessionHasErrorsIn('bulk', ['domains' => 'Your role in this account doesn’t allow that.']);
    $this->actingAs($this->owner)->post(route('account.bulk.store'), ['action' => 'lock'])->assertSessionHasErrorsIn('bulk', ['domains' => 'Choose at least one domain.']);
    $this->post(route('account.bulk.store'), ['domains' => ['yksi.com']])->assertSessionHasErrorsIn('bulk', ['action' => 'Say what is to be done with them.']);
});

it('takes all the domains a filtered list shows, up to a limit', function () {
    another('kaksi.com');
    another('vanha.com', ['status' => DomainStatus::Expired]);
    another('toinen-kaksi.com');

    $this->actingAs($this->owner)->post(route('account.bulk.store'), ['action' => 'lock', 'everything' => '1', 'status' => 'current', 'q' => 'kaksi'])->assertSessionHasNoErrors();
    expect(BulkRun::query()->sole()->items()->pluck('domain_name')->all())->toBe(['kaksi.com', 'toinen-kaksi.com']);

    config()->set('northname.portfolio.bulk_most', 3);
    $this->post(route('account.bulk.store'), ['action' => 'lock', 'everything' => '1', 'status' => 'all'])
        ->assertSessionHasErrorsIn('bulk', ['domains' => 'Choose at most 3 domains at a time.']);
});

it('is nobody else’s business', function () {
    $run = chooseFor(BulkAction::Lock, ['yksi.com']);
    $stranger = User::factory()->create();
    Account::factory()->create()->users()->attach($stranger->id, ['role' => AccountRole::Owner->value]);

    $this->actingAs($stranger)->get(route('account.bulk.show', $run))->assertNotFound();
    startRun($run, user: $stranger)->assertNotFound();
    Livewire::actingAs($stranger)->test(BulkProgress::class, ['bulkRun' => $run])->assertNotFound();

    expect($run->refresh()->status)->toBe(BulkRunStatus::Draft);
});

it('locks those that aren’t locked, and says how each went', function () {
    domainNamed('yksi.com')->update(['transfer_lock' => false]);
    another('lukossa.com');
    another('suomi.fi', ['transfer_lock' => false]);
    another('vanha.com', ['transfer_lock' => false, 'status' => DomainStatus::Expired]);

    $run = chooseFor(BulkAction::Lock, ['yksi.com', 'lukossa.com', 'suomi.fi', 'vanha.com']);
    startRun($run)->assertRedirect(route('account.bulk.show', $run));

    expect(outcomes($run->refresh()))->toBe([
        'lukossa.com' => 'done',
        'suomi.fi' => 'succeeded',
        'vanha.com' => 'vanha.com can’t be changed while it is not active.',
        'yksi.com' => 'succeeded',
    ])->and($run->status)->toBe(BulkRunStatus::Finished)
        ->and(domainNamed('yksi.com')->transfer_lock)->toBeTrue()
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::SetLock->value)->count())->toBe(2);

    Livewire::actingAs($this->owner)->test(BulkProgress::class, ['bulkRun' => $run])
        ->assertSee('Done, except for 1 domain.')
        ->assertSee('Left as it was')
        ->assertSee('vanha.com can’t be changed while it is not active.')
        ->assertDontSeeHtml('wire:poll');

    // Sent twice, it shows how it went instead of starting again.
    startRun($run)->assertRedirect(route('account.bulk.show', $run));
    expect(RegistryOperation::query()->where('type', RegistryOperationType::SetLock->value)->count())->toBe(2);
});

it('gives them all the same nameservers, with one alert for all', function () {
    another('kaksi.com');
    another('hylly.com', ['suspended_at' => now()]);
    $has = another('on-jo.com');
    $has->nameservers()->create(['hostname' => 'ns1.uusi.net', 'position' => 1]);
    $has->nameservers()->create(['hostname' => 'ns2.uusi.net', 'position' => 2]);

    $run = chooseFor(BulkAction::Nameservers, ['yksi.com', 'kaksi.com', 'hylly.com', 'on-jo.com']);

    startRun($run, ['nameservers' => "ns1.uusi.net 192.0.2.1\nns2.uusi.net"])->assertSessionHasErrorsIn('bulk', ['nameservers']);
    startRun($run, ['nameservers' => 'ns1.uusi.net'])->assertSessionHasErrorsIn('bulk', ['nameservers']);
    expect($run->refresh()->status)->toBe(BulkRunStatus::Draft);

    startRun($run, ['nameservers' => "NS1.uusi.net\nns2.uusi.net"])->assertSessionHasNoErrors();
    $run->refresh();

    expect(outcomes($run)['yksi.com'])->toBe('succeeded')
        ->and(outcomes($run)['kaksi.com'])->toBe('succeeded')
        ->and(outcomes($run)['on-jo.com'])->toBe('done')
        ->and(outcomes($run)['hylly.com'])->toContain('is suspended because of a report of abuse')
        ->and(domainNamed('kaksi.com')->nameservers()->pluck('hostname')->all())->toBe(['ns1.uusi.net', 'ns2.uusi.net']);

    Notification::assertSentToTimes($this->owner, SecurityAlert::class, 1);
    Notification::assertSentTo($this->owner, SecurityAlert::class, function (SecurityAlert $alert): bool {
        $mail = $alert->toMail($this->owner);

        return $alert->kind === SecurityAlerts::MANY_NAMESERVERS_CHANGED
            && $mail->subject === 'Security alert: the nameservers of 4 domains are being changed'
            && str_contains(implode("\n", $mail->introLines), 'yksi.com');
    });
});

it('waits for the owners as one change where they want that, and does nothing if one of them says no', function () {
    another('kaksi.com');
    $this->account->update(['change_delay' => true]);
    $second = User::factory()->create();
    $this->account->users()->attach($second->id, ['role' => AccountRole::Owner->value]);

    $run = chooseFor(BulkAction::Nameservers, ['yksi.com', 'kaksi.com']);
    startRun($run, ['nameservers' => "ns1.uusi.net\nns2.uusi.net"])->assertSessionHasNoErrors();
    $held = DelayedChange::query()->sole();

    expect($run->refresh()->status)->toBe(BulkRunStatus::Held)
        ->and($held->kind)->toBe(DelayedChangeKind::Bulk)
        ->and(RegistryOperation::query()->count())->toBe(0);

    Notification::assertNotSentTo($this->owner, SecurityAlert::class);
    Notification::assertSentTo([$this->owner, $second], ChangeDelayed::class, fn (ChangeDelayed $notice): bool => str_contains(
        implode("\n", $notice->toMail($this->owner)->introLines),
        'New nameservers for 2 domains (ns1.uusi.net, ns2.uusi.net): kaksi.com, yksi.com',
    ));

    $this->actingAs($this->owner)->get(route('account.bulk.show', $run))->assertSee('it starts once they have all confirmed it');

    // Locking hands nothing to anybody, so it doesn't wait; another run of the same kind has a wait of its own.
    startRun(chooseFor(BulkAction::Lock, ['yksi.com']))->assertSessionHasNoErrors();
    $other = chooseFor(BulkAction::Nameservers, ['yksi.com']);
    startRun($other, ['nameservers' => "ns1.muu.net\nns2.muu.net"])->assertSessionHasNoErrors();

    expect(DelayedChange::query()->where('status', DelayedChangeStatus::Waiting->value)->count())->toBe(2);

    $this->post(SecurityLinks::delayedChange(DelayedChange::query()->latest('id')->firstOrFail(), 'cancel', $second))->assertOk();
    expect($other->refresh()->status)->toBe(BulkRunStatus::Cancelled);

    $this->post(SecurityLinks::delayedChange($held, 'confirm', $this->owner))->assertOk();
    $this->post(SecurityLinks::delayedChange($held, 'confirm', $second))->assertOk();

    expect($run->refresh()->status)->toBe(BulkRunStatus::Finished)
        ->and(outcomes($run))->toBe(['kaksi.com' => 'succeeded', 'yksi.com' => 'succeeded'])
        ->and(domainNamed('yksi.com')->nameservers()->pluck('hostname')->all())->toBe(['ns1.uusi.net', 'ns2.uusi.net']);
});

it('unlocks many, except those that have no lock or stand in a frozen account', function () {
    another('suomi.fi');
    $run = chooseFor(BulkAction::Unlock, ['yksi.com', 'suomi.fi']);
    startRun($run);

    expect(outcomes($run))->toBe(['suomi.fi' => 'A .fi domain has no separate lock. Ask for a transfer key instead.', 'yksi.com' => 'succeeded'])
        ->and(domainNamed('yksi.com')->transfer_lock)->toBeFalse();

    domainNamed('yksi.com')->update(['transfer_lock' => true]);
    $this->account->update(['frozen_at' => now()]);
    $run = chooseFor(BulkAction::Unlock, ['yksi.com']);
    startRun($run);

    expect(outcomes($run)['yksi.com'])->toContain('This account is frozen');
});

it('switches automatic renewal off and on for many', function () {
    another('kaksi.com', ['auto_renew' => false]);

    startRun(chooseFor(BulkAction::AutoRenewOff, ['yksi.com', 'kaksi.com']))->assertSessionHasNoErrors();
    expect(Domain::query()->where('account_id', $this->account->id)->pluck('auto_renew')->unique()->all())->toBe([false]);

    startRun(chooseFor(BulkAction::AutoRenewOn, ['yksi.com', 'kaksi.com']));
    expect(Domain::query()->where('account_id', $this->account->id)->pluck('auto_renew')->unique()->all())->toBe([true]);
});

it('renews several in one order, and refunds only the one the registry refuses', function () {
    another('kaksi.com');
    another('suomi.fi');
    another('palautus.com', ['status' => DomainStatus::Redemption]);
    app(Ledger::class)->credit($this->account, 10000, LedgerEntryType::Adjustment, 'Test credit');

    $run = chooseFor(BulkAction::Renew, ['yksi.com', 'kaksi.com', 'suomi.fi', 'palautus.com']);

    // 2 × 11,99 € + 15,99 €; the one in redemption can't be renewed, and says so.
    $this->get(route('account.bulk.show', $run))->assertOk()
        ->assertSee('Renew 4 domains')
        ->assertSee('€39.97')
        ->assertSee('palautus.com can’t be renewed online right now.')
        ->assertSee('Those without a price are left out of the order.');

    startRun($run, ['years' => 1, 'total' => 3997, 'gateway' => 'account_credit'])->assertSessionHasErrorsIn('bulk', ['start_now']);
    startRun($run, ['years' => 1, 'total' => 3997, 'start_now' => '1'])->assertSessionHasErrorsIn('bulk', ['gateway' => 'Choose a payment method.']);
    startRun($run, ['years' => 1, 'total' => 3000, 'gateway' => 'account_credit', 'start_now' => '1'])
        ->assertRedirect(route('account.bulk.show', ['bulkRun' => $run, 'years' => 1]))
        ->assertSessionHasErrorsIn('bulk', ['years' => 'The total has changed. Check it, and order again.']);
    startRun($run, ['years' => 5, 'total' => 3997, 'gateway' => 'account_credit', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('bulk', ['years' => 'None of these domains can be renewed right now.']);
    expect(Order::query()->count())->toBe(0);

    $this->registry->failNext('renew', RegistryError::permanent(RegistryError::INVALID_REQUEST, 'No.'));
    startRun($run, ['years' => 1, 'total' => 3997, 'gateway' => 'account_credit', 'start_now' => '1']);
    $order = Order::query()->sole();

    expect($order->total_cents)->toBe(3997)
        ->and($order->status)->toBe(OrderStatus::PartiallyFailed)
        ->and($order->items()->orderBy('id')->get()->map(fn (OrderItem $item): array => [$item->domain_name, $item->status])->all())->toBe([
            ['kaksi.com', OrderItemStatus::Failed],
            ['suomi.fi', OrderItemStatus::Completed],
            ['yksi.com', OrderItemStatus::Completed],
        ])
        ->and($this->account->creditBalanceCents())->toBe(10000 - 3997 + 1199)
        ->and($order->agreements()->pluck('key')->sort()->values()->all())->toBe(['our_terms', 'start_now'])
        ->and($run->refresh()->status)->toBe(BulkRunStatus::Finished)
        ->and($run->details)->toBe(['order' => $order->uuid]);

    Notification::assertSentToTimes($this->owner, OrderItemRefunded::class, 1);
    Livewire::actingAs($this->owner)->test(OrderItems::class, ['of' => $order])->assertSee('kaksi.com')->assertSee('Not done, and refunded');
    $this->get(route('account.bulk.show', $run))->assertSee('They are in one order')->assertSee(route('account.orders.show', $order->uuid), false);
});

it('pays for several renewals with one bank transfer, and doesn’t offer them again meanwhile', function () {
    another('kaksi.com');
    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'bank_account_name', 'Northname Test', null);
    $settings->set('payments', 'bank_iban', 'FI21 1234 5600 0007 85', null);
    $settings->set('payments', 'bank_bic', 'NDEAFIHH', null);

    startRun(chooseFor(BulkAction::Renew, ['yksi.com', 'kaksi.com']), ['years' => 1, 'total' => 2398, 'gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertRedirect(route('account.orders.show', Order::query()->sole()->uuid));

    expect(Order::query()->sole()->paymentRequests()->sole()->amount_cents)->toBe(2398)
        ->and($this->registry->callCount('renew'))->toBe(0);

    $this->get(route('account.bulk.show', chooseFor(BulkAction::Renew, ['yksi.com', 'kaksi.com'])))
        ->assertSee('A renewal of yksi.com is already waiting for payment.')
        ->assertDontSee('Renew and pay');
});

it('takes a promo code for several renewals, and the last use of one where it takes off the most', function () {
    another('suomi.fi');
    app(Ledger::class)->credit($this->account, 10000, LedgerEntryType::Adjustment, 'Test credit');
    $code = PromoCode::factory()->create(['code' => 'RENEW', 'actions' => ['renew'], 'most_uses_each' => 1]);
    $run = chooseFor(BulkAction::Renew, ['yksi.com', 'suomi.fi']);
    $page = fn (string $typed) => $this->get(route('account.bulk.show', ['bulkRun' => $run, 'code' => $typed]))->assertOk();

    // 11,99 € + 15,99 €, less 20 % of the dearer one.
    $page('')->assertSeeText('€27.98')->assertSeeText('Have a promo code?');
    $page('renew')->assertSeeText('€24.78')->assertSeeText('instead of €15.99')->assertDontSeeText('instead of €11.99');
    $page('typo')->assertSeeText('We don’t know the code TYPO.')->assertSeeText('€27.98');

    startRun($run, ['years' => 1, 'total' => 2798, 'gateway' => 'account_credit', 'start_now' => '1', 'code' => 'renew'])->assertSessionHasErrorsIn('bulk', ['years' => 'The total has changed. Check it, and order again.']);
    startRun($run, ['years' => 1, 'total' => 2478, 'gateway' => 'account_credit', 'start_now' => '1', 'code' => 'typo'])->assertSessionHasErrorsIn('bulk', ['years']);
    expect(Order::query()->exists())->toBeFalse();

    startRun($run, ['years' => 1, 'total' => 2478, 'gateway' => 'account_credit', 'start_now' => '1', 'code' => 'renew'])->assertSessionHasNoErrors();
    expect(Order::query()->sole()->items()->orderBy('id')->pluck('discount_cents', 'domain_name')->all())->toBe(['suomi.fi' => 320, 'yksi.com' => 0])
        ->and($this->account->creditBalanceCents())->toBe(10000 - 2478)
        ->and($code->left($this->account))->toBe(0);
});

it('says nothing against a code that one of the domains keeps, though it has ended', function () {
    $second = another('kaksi.com');
    $code = PromoCode::factory()->create(['code' => 'FOREVER', 'every_year' => true, 'ends_at' => now()->subDay()]);
    $second->promoCodes()->attach($code);
    app(Ledger::class)->credit($this->account, 10000, LedgerEntryType::Adjustment, 'Test credit');
    $run = chooseFor(BulkAction::Renew, ['yksi.com', 'kaksi.com']);

    // One keeps its 20 %, for the other the code is over.
    $this->get(route('account.bulk.show', ['bulkRun' => $run, 'code' => 'forever']))->assertOk()
        ->assertSeeText('FOREVER: 20% off every year, renewals too')
        ->assertSeeText('€21.58')
        ->assertDontSee('id="renew-code-problem"', false);
    startRun($run, ['years' => 1, 'total' => 2158, 'gateway' => 'account_credit', 'start_now' => '1', 'code' => 'forever'])->assertSessionHasNoErrors();
    expect(Order::query()->sole()->total_cents)->toBe(2158)
        ->and($code->uses())->toBe(0);
});

it('sets up a service in the DNS of many, as it was shown, and leaves out a zone that has changed since', function () {
    [, , $second, $secondZone] = northnameDnsDomain($this->registry, 'kaksi.com');
    [, , $third, $thirdZone] = northnameDnsDomain($this->registry, 'kolme.com');

    foreach ([$second, $third] as $domain) {
        $domain->update(['account_id' => $this->account->id]);
        $domain->dnsZone()->update(['account_id' => $this->account->id]);
    }

    $run = chooseFor(BulkAction::Template, ['yksi.com', 'kaksi.com', 'kolme.com']);
    $this->get(route('account.bulk.show', $run))->assertOk()->assertSee('Google Workspace');
    $this->get(route('account.bulk.show', ['bulkRun' => $run, 'service' => 'google-workspace']))->assertOk()->assertSee('What you write here goes into every one of the domains.');

    // A mistake in the form is a mistake in all of them, and stands at its field.
    $this->post(route('account.bulk.preview', $run), ['service' => 'google-search-console', 'values' => ['verification' => '']])
        ->assertRedirect(route('account.bulk.show', ['bulkRun' => $run, 'service' => 'google-search-console']))
        ->assertSessionHasErrorsIn('dnsTemplate', ['values.verification']);

    $preview = $this->post(route('account.bulk.preview', $run), ['service' => 'google-workspace', 'values' => ['verification' => 'abc123']])->assertOk()
        ->assertSee('google-site-verification=abc123')
        ->assertSee('yksi.com has no zone on Northname DNS')
        ->assertSee('Change 2 domains');
    $shown = array_map(fn ($plan): string => $plan->fingerprint(), array_filter($preview->viewData('plans'), is_object(...)));

    expect(array_keys($shown))->toBe(['kaksi.com', 'kolme.com'])
        ->and($secondZone->records()->where('content', 'like', '%abc123%')->exists())->toBeFalse();

    // Somebody sets up email there meanwhile, which nobody has agreed to lose.
    $thirdZone->records()->where('type', 'MX')->update(['content' => '10 mail.muualla.net.']);
    startRun($run, ['service' => 'google-workspace', 'host' => '', 'values' => ['verification' => 'abc123'], 'shown' => $shown])->assertSessionHasNoErrors();
    $outcomes = outcomes($run->refresh());

    expect($outcomes['kaksi.com'])->toBe('done')
        ->and($outcomes['kolme.com'])->toBe('The zone changed after these changes were shown. Check them again, then apply.')
        ->and($outcomes['yksi.com'])->toBe('Left out: the changes shown didn’t include this domain.')
        ->and($secondZone->records()->where('content', 'like', '%abc123%')->count())->toBe(1)
        ->and($thirdZone->records()->where('content', 'like', '%abc123%')->count())->toBe(0);
});

it('goes on with a run whose job died, and leaves alone a domain that has left the account meanwhile', function () {
    $gone = another('kaksi.com', ['transfer_lock' => false]);
    domainNamed('yksi.com')->update(['transfer_lock' => false]);
    $run = chooseFor(BulkAction::Lock, ['yksi.com', 'kaksi.com']);
    $run->update(['status' => BulkRunStatus::Running, 'started_at' => now()]);
    $gone->update(['account_id' => Account::factory()->create()->id]);

    $this->artisan('portfolio:close')->assertSuccessful();
    expect($run->refresh()->status)->toBe(BulkRunStatus::Running);

    $this->travel(11)->minutes();
    $this->artisan('portfolio:close')->assertSuccessful();

    expect($run->refresh()->status)->toBe(BulkRunStatus::Finished)
        ->and(outcomes($run))->toBe(['kaksi.com' => 'The domain is no longer in this account.', 'yksi.com' => 'succeeded'])
        ->and($gone->refresh()->transfer_lock)->toBeFalse();
});
