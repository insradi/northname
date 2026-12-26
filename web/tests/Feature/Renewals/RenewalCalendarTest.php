<?php

use App\Billing\Ledger;
use App\Enums\AccountRole;
use App\Enums\DomainStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PriceAction;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\DomainNotice;
use App\Models\Order;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Notifications\DomainExpiryNotice;
use App\Notifications\OrderItemRefunded;
use App\Notifications\OrderPlaced;
use App\Pricing\PriceQuoter;
use App\Registry\BackendManager;
use App\Registry\Pipeline\OperationControl;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/*
 * Renewals and expiry (P42) over a fake calendar: the hourly `domains:renewals` run, with the clock moved from one
 * day that matters to the next, against the fake registry. .com here has a month of grace and a month of redemption
 * (like most gTLDs at Dynadot); .fi has the law's month of grace and no redemption.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'bank_account_name', 'Northname Test', null);
    $settings->set('payments', 'bank_iban', 'FI21 1234 5600 0007 85', null);
    $settings->set('payments', 'bank_bic', 'NDEAFIHH', null);

    $com = Tld::query()->where('name', 'com')->sole();
    $com->update(['grace_period_days' => 30, 'redemption_period_days' => 30]);
    TldCost::factory()->for($com)->create(['action' => PriceAction::Restore, 'years' => 1, 'cost_cents' => 8000]);
});

function renewalsRun(): void
{
    test()->artisan('domains:renewals')->assertSuccessful();
}

/**
 * The kinds of expiry notice this person got, oldest first.
 *
 * @return list<string>
 */
function renewalsKinds(object $notifiable): array
{
    return Notification::sent($notifiable, DomainExpiryNotice::class)
        ->map(fn (DomainExpiryNotice $notice): string => $notice->kind)
        ->values()
        ->all();
}

/**
 * Everything a notice says to this reader, links included.
 */
function renewalsText(DomainExpiryNotice $notice, object $notifiable): string
{
    $mail = $notice->toMail($notifiable);

    return implode("\n", [(string) $mail->subject, ...$mail->introLines, (string) $mail->actionText, (string) $mail->actionUrl, ...$mail->outroLines]);
}

function renewalsNotice(object $notifiable, string $kind): DomainExpiryNotice
{
    $notice = Notification::sent($notifiable, DomainExpiryNotice::class)->first(fn (DomainExpiryNotice $notice): bool => $notice->kind === $kind);
    expect($notice)->toBeInstanceOf(DomainExpiryNotice::class);

    return $notice;
}

function renewalsCredit(User $user, int $cents): void
{
    app(Ledger::class)->credit($user->accounts()->firstOrFail(), $cents, LedgerEntryType::Adjustment, 'Test credit');
}

it('reminds at 60 and 30 days, then renews from account credit two weeks before expiry', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    renewalsCredit($user, 5000);
    $expires = CarbonImmutable::instance($domain->expires_at);

    $this->travelTo($expires->subDays(61));
    renewalsRun();

    expect(renewalsKinds($user))->toBe([]);

    $this->travelTo($expires->subDays(60));
    renewalsRun();
    renewalsRun();
    $this->travelTo($expires->subDays(30));
    renewalsRun();

    expect(renewalsKinds($user))->toBe(['before_60', 'before_30'])
        ->and(renewalsText(renewalsNotice($user, 'before_60'), $user))
        ->toContain('oma-nimi.com expires on '.LocaleFormat::date($expires))
        ->toContain('Automatic renewal is on: on '.LocaleFormat::date($expires->subDays(14)).' we renew it for a year from your account credit, at today’s price of €11.99.')
        ->toContain(route('account.domains.show', 'oma-nimi.com').'#renew');

    // Two weeks before it expires (the lead time for Dynadot), the renewal is paid from credit.
    $this->travelTo($expires->subDays(14)->addHour());
    renewalsRun();

    $order = Order::query()->sole();
    $operation = clientAreaOperation(RegistryOperationType::Renew);

    expect($order->status)->toBe(OrderStatus::Completed)
        ->and($order->user_id)->toBeNull()
        ->and($order->items()->sole()->type)->toBe(OrderItemType::Renew)
        ->and($order->total_cents)->toBe(1199)
        ->and($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->getAttribute('request')['current_expiry'])->toBe($expires->toDateString())
        ->and($domain->fresh()->expires_at->toDateString())->toBe($expires->addYear()->toDateString())
        ->and($account->creditBalanceCents())->toBe(5000 - 1199)
        ->and(AuditLog::query()->where('event', 'order.placed')->sole()->context['automatic'] ?? null)->toBeTrue()
        ->and(renewalsKinds($user))->toBe(['before_60', 'before_30', 'auto_renewed'])
        ->and(renewalsText(renewalsNotice($user, 'auto_renewed'), $user))
        ->toContain('€11.99 was paid from your account credit')
        ->toContain('Your account credit is now €38.01.')
        ->toContain(route('account.orders.show', $order->uuid));

    // The old year's last reminders never go: the domain now expires a year later. Nothing is renewed twice.
    foreach ([$expires->subDays(7), $expires->subDay(), $expires->addDay(), $expires->addDays(40)] as $day) {
        $this->travelTo($day);
        renewalsRun();
    }

    expect(renewalsKinds($user))->toBe(['before_60', 'before_30', 'auto_renewed'])
        ->and($domain->fresh()->status)->toBe(DomainStatus::Active)
        ->and(Order::query()->count())->toBe(1)
        ->and($this->registry->callCount('renew'))->toBe(1);
});

it('tells the payers once when credit is short, with a link for every way to pay, and renews once credit is added', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $billing = User::factory()->create();
    $technical = User::factory()->create();
    $account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    renewalsCredit($user, 500);
    $expires = CarbonImmutable::instance($domain->expires_at);
    $holder = (string) $domain->contacts()->firstOrFail()->email;

    $this->travelTo($expires->subDays(14)->addHour());
    renewalsRun();
    renewalsRun();

    // A domain met late gets only the latest reminder; the shortfall is told once, to the members who can pay.
    expect(Order::query()->count())->toBe(0)
        ->and(renewalsKinds($user))->toBe(['credit_short', 'before_30'])
        ->and(renewalsKinds($billing))->toBe(['credit_short', 'before_30'])
        ->and(renewalsKinds($technical))->toBe([]);

    $short = renewalsText(renewalsNotice($user, 'credit_short'), $user);

    expect($short)
        ->toContain('We couldn’t renew oma-nimi.com automatically')
        ->toContain('your account credit (€5.00) doesn’t cover the €11.99 a year costs at today’s price')
        ->toContain('[Renew with Bank transfer]('.route('account.domains.show', ['domain' => 'oma-nimi.com', 'pay' => 'bank_transfer']).'#renew)')
        ->toContain('[Add account credit]('.route('account.credit').')')
        ->not->toContain('pay=account_credit');

    expect(renewalsText(renewalsNotice($user, 'before_30'), $user))
        ->toContain('Automatic renewal is on, but your account credit (€5.00) doesn’t cover the renewal, €11.99 a year at today’s price. Add credit, or renew it now with another payment method.');

    // The holder hears about the expiry, without payment links, but not about the account's credit.
    Notification::assertSentOnDemand(DomainExpiryNotice::class, function (DomainExpiryNotice $notice, array $channels, AnonymousNotifiable $notifiable) use ($holder): bool {
        $text = renewalsText($notice, $notifiable);

        return $notifiable->routes['mail'] === $holder
            && $notice->kind === 'before_30'
            && str_contains($text, 'you are the holder of oma-nimi.com')
            && ! str_contains($text, '/account/domains/');
    });
    Notification::assertSentOnDemandTimes(DomainExpiryNotice::class, 1);

    // The link opens the renewal form with bank transfer chosen.
    $this->actingAs($user)->get(route('account.domains.show', ['domain' => 'oma-nimi.com', 'pay' => 'bank_transfer']))
        ->assertOk()
        ->assertSee('<option value="bank_transfer" selected>', false)
        ->assertSee(route('account.credit'), false);

    // Credit added later is spent at the next run.
    renewalsCredit($user, 1000);
    $this->travel(1)->hours();
    renewalsRun();

    expect(Order::query()->sole()->status)->toBe(OrderStatus::Completed)
        ->and($domain->fresh()->expires_at->toDateString())->toBe($expires->addYear()->toDateString())
        ->and($account->creditBalanceCents())->toBe(1500 - 1199)
        ->and(renewalsKinds($user))->toBe(['credit_short', 'before_30', 'auto_renewed']);
});

it('lets a domain expire, keeps it renewable in its grace period, then restores it from redemption', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $domain->update(['auto_renew' => false]);
    $expires = CarbonImmutable::instance($domain->expires_at);
    $restorePrice = app(PriceQuoter::class)->quote($domain->tld()->firstOrFail(), PriceAction::Restore, 1)->priceCents + 1199;

    $this->travelTo($expires->subDays(3));
    renewalsRun();

    expect(renewalsKinds($user))->toBe(['before_7'])
        ->and(renewalsText(renewalsNotice($user, 'before_7'), $user))
        ->toContain('Automatic renewal is off, so it expires unless it is renewed. A year costs €11.99 at today’s price.');

    // The expiry date passes.
    $this->travelTo($expires->addHour());
    renewalsRun();

    expect($domain->fresh()->status)->toBe(DomainStatus::Expired)
        ->and(renewalsKinds($user))->toBe(['before_7', 'expired'])
        ->and(renewalsText(renewalsNotice($user, 'expired'), $user))
        ->toContain('oma-nimi.com expired on '.LocaleFormat::date($expires))
        ->toContain('You can still renew it until '.LocaleFormat::date($expires->addDays(30)).' at the usual price: €11.99 for a year at today’s price.');

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('oma-nimi.com expired on '.LocaleFormat::date($expires).'. Renew it by '.LocaleFormat::date($expires->addDays(30)).' to keep it.')
        ->assertSee(route('account.domains.renew', $domain), false);

    // The grace period runs out: the registry holds it in redemption, and only a restore brings it back.
    $this->travelTo($expires->addDays(30)->addHour());
    $this->registry->inRedemption('oma-nimi.com');
    renewalsRun();

    expect($domain->fresh()->status)->toBe(DomainStatus::Redemption)
        ->and(renewalsKinds($user))->toBe(['before_7', 'expired', 'redemption'])
        ->and(renewalsText(renewalsNotice($user, 'redemption'), $user))
        ->toContain('You can still restore it until '.LocaleFormat::date($expires->addDays(60)).'. Restoring costs '.LocaleFormat::money($restorePrice).' at today’s price: the registry’s restore fee and a year’s renewal.');

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('Restoring it costs '.LocaleFormat::money($restorePrice), false)
        ->assertSee(route('account.domains.restore', $domain), false)
        ->assertDontSee(route('account.domains.renew', $domain), false);

    $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('renew', ['years']);

    // Restored from credit: the restore fee and a year's renewal, from the expiry it had.
    renewalsCredit($user, 20000);

    $this->actingAs($user)->post(route('account.domains.restore', $domain), ['gateway' => 'account_credit', 'start_now' => '1'])
        ->assertRedirect(route('account.orders.show', Order::query()->sole()->uuid));

    $order = Order::query()->sole();

    expect($order->status)->toBe(OrderStatus::Completed)
        ->and($order->items()->sole()->type)->toBe(OrderItemType::Restore)
        ->and($order->total_cents)->toBe($restorePrice)
        ->and(clientAreaOperation(RegistryOperationType::Restore)->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($this->registry->isInRedemption('oma-nimi.com'))->toBeFalse()
        ->and($domain->fresh()->status)->toBe(DomainStatus::Active)
        ->and($domain->fresh()->expires_at->toDateString())->toBe($expires->addYear()->toDateString())
        ->and($account->creditBalanceCents())->toBe(20000 - $restorePrice);

    Notification::assertSentTo($user, OrderPlaced::class, function (OrderPlaced $notification) use ($user): bool {
        $lines = implode("\n", $notification->toMail($user)->introLines);

        return str_contains($lines, 'We have your order to restore oma-nimi.com.') && str_contains($lines, 'The restore has started');
    });

    // Back to normal: no last-chance or deletion notice for the old expiry date.
    $this->travelTo($expires->addDays(55));
    renewalsRun();

    expect(renewalsKinds($user))->toBe(['before_7', 'expired', 'redemption'])
        ->and($domain->fresh()->status)->toBe(DomainStatus::Active);
});

it('deletes an unrenewed .fi domain a month after it expires, with a last-chance notice the week before', function () {
    [$user, , $domain] = clientAreaDomain($this->registry, 'vanha-nimi.fi');
    $domain->update(['auto_renew' => false]);
    $expires = CarbonImmutable::instance($domain->expires_at);

    foreach ([$expires->addHour(), $expires->addDays(23)->addHour(), $expires->addDays(30)->addHour(), $expires->addDays(31), $expires->addDays(45)] as $moment) {
        $this->travelTo($moment);
        renewalsRun();
    }

    expect($domain->fresh()->status)->toBe(DomainStatus::Deleted)
        ->and(renewalsKinds($user))->toBe(['expired', 'last_chance', 'deleted'])
        ->and(renewalsText(renewalsNotice($user, 'last_chance'), $user))
        ->toContain('After '.LocaleFormat::date($expires->addDays(30)).', vanha-nimi.fi is deleted and anyone can register it.')
        ->toContain('Renewing it for a year costs €15.99 at today’s price.')
        ->and(renewalsText(renewalsNotice($user, 'deleted'), $user))
        ->toContain('vanha-nimi.fi was not renewed, and the registry has deleted it.')
        // .fi has no redemption period: it goes straight from expired to deleted.
        ->and(AuditLog::query()->where('event', 'domain.redemption')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'domain.deleted')->sole()->context['from'])->toBe('expired');

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('vanha-nimi.fi was not renewed, and the registry has deleted it.')
        ->assertDontSee(route('account.domains.renew', $domain), false);
});

it('leaves a domain expired when the catalogue doesn’t know its ending’s periods, and asks staff once', function () {
    $staff = User::factory()->staff()->create();
    Tld::query()->where('name', 'com')->update(['grace_period_days' => null, 'redemption_period_days' => null]);
    [$user, , $domain] = clientAreaDomain($this->registry);
    $domain->update(['auto_renew' => false]);
    $expires = CarbonImmutable::instance($domain->expires_at);

    foreach ([$expires->addHour(), $expires->addDays(40), $expires->addDays(100)] as $moment) {
        $this->travelTo($moment);
        renewalsRun();
    }

    expect($domain->fresh()->status)->toBe(DomainStatus::Expired)
        ->and(renewalsKinds($user))->toBe(['expired'])
        ->and(renewalsText(renewalsNotice($user, 'expired'), $user))
        ->toContain('Renew it as soon as you can: the registry keeps an expired domain only for a short time.')
        ->and(DomainNotice::query()->where('kind', 'staff_periods')->count())->toBe(1);

    Notification::assertSentToTimes($staff, DatabaseNotification::class, 1);
});

it('doesn’t try an automatic renewal again after the registry refused it, and gives the money back', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    renewalsCredit($user, 5000);
    $expires = CarbonImmutable::instance($domain->expires_at);
    $this->registry->failNext('renew', RegistryError::permanent(RegistryError::INVALID_REQUEST, 'The registry refused the renewal.'));

    $this->travelTo($expires->subDays(14)->addHour());
    renewalsRun();
    $this->travel(1)->hours();
    renewalsRun();

    // One order, refunded to credit; the first owner hears about it although nobody placed the order.
    expect(Order::query()->count())->toBe(1)
        ->and(clientAreaOperation(RegistryOperationType::Renew)->status)->toBe(RegistryOperationStatus::Failed)
        ->and($account->creditBalanceCents())->toBe(5000)
        ->and($this->registry->callCount('renew'))->toBe(1);

    Notification::assertSentTo($user, OrderItemRefunded::class);

    $this->travelTo($expires->subDays(5));
    renewalsRun();

    expect(renewalsText(renewalsNotice($user, 'before_7'), $user))
        ->toContain('Automatic renewal did not go through this time. Renew it yourself, or contact us.');
});

it('finishes a restore a person did by hand at the registry once staff retry it', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $staff = User::factory()->staff()->create();
    $domain->update(['auto_renew' => false]);
    $expires = CarbonImmutable::instance($domain->expires_at);

    $this->travelTo($expires->addDays(31));
    renewalsRun();
    $this->registry->inRedemption('oma-nimi.com');
    renewalsCredit($user, 20000);

    // Like Dynadot and OVH: the registry's API can't restore, so the operation waits for a person.
    $this->registry->failNext('restore', RegistryError::needsHuman(RegistryError::NOT_SUPPORTED, 'Restore it by hand, then retry.'));

    $this->actingAs($user)->post(route('account.domains.restore', $domain), ['gateway' => 'account_credit', 'start_now' => '1'])->assertRedirect();

    $operation = clientAreaOperation(RegistryOperationType::Restore);

    expect($operation->status)->toBe(RegistryOperationStatus::NeedsHuman)
        ->and($domain->fresh()->status)->toBe(DomainStatus::Redemption);

    // Staff restore it in the registry's panel, then press "Retry now": the retry sees the new expiry date.
    $this->registry->restore('oma-nimi.com', $expires);
    app(OperationControl::class)->retry($operation, $staff);

    expect($operation->fresh()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($this->registry->callCount('restore'))->toBe(2)
        ->and($domain->fresh()->status)->toBe(DomainStatus::Active)
        ->and($domain->fresh()->expires_at->toDateString())->toBe($expires->addYear()->toDateString())
        ->and(Order::query()->sole()->status)->toBe(OrderStatus::Completed);
});

it('describes automatic renewal on the domain page by what the credit covers', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $expires = CarbonImmutable::instance($domain->expires_at);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('On: on '.LocaleFormat::date($expires->subDays(14)).' we renew oma-nimi.com from your account credit, but your credit (€0.00) doesn’t cover the €11.99 a year costs at today’s price yet.')
        ->assertSee(route('account.credit'), false);

    renewalsCredit($user, 2000);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('On: on '.LocaleFormat::date($expires->subDays(14)).' we renew oma-nimi.com for a year from your account credit, at today’s price of €11.99.');

    $domain->update(['auto_renew' => false]);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertSee('Off: oma-nimi.com expires unless you renew it yourself.');
});

it('refuses restores that aren’t for a domain in redemption, or by members who can’t pay', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($user)->post(route('account.domains.restore', $domain), ['gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('restore', ['gateway']);

    $domain->update(['status' => DomainStatus::Redemption]);

    $this->actingAs($technical)->post(route('account.domains.restore', $domain), ['gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('restore', ['gateway']);

    $this->actingAs($user)->post(route('account.domains.restore', $domain), ['gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasNoErrors();

    // The order waits for the bank transfer, and a second restore is refused meanwhile.
    expect(Order::query()->sole()->status)->toBe(OrderStatus::PendingPayment);

    $this->actingAs($user)->get(route('account.domains.show', $domain))->assertSee('A restore is waiting for payment.');
    $this->actingAs($user)->post(route('account.domains.restore', $domain), ['gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('restore', ['gateway']);
});
