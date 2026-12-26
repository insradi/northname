<?php

use App\Billing\Ledger;
use App\Enums\AccountRole;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Notifications\OrderPlaced;
use App\Notifications\PaymentReceived;
use App\Payments\PaymentSettlement;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'bank_account_name', 'Northname Test', null);
    $settings->set('payments', 'bank_iban', 'FI21 1234 5600 0007 85', null);
    $settings->set('payments', 'bank_bic', 'NDEAFIHH', null);
});

it('renews from account credit at once, through a renew operation', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $expires = $domain->expires_at;
    app(Ledger::class)->credit($account, 5000, LedgerEntryType::Adjustment, 'Test credit');

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('1 year · €11.99', false);

    $response = $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'account_credit', 'start_now' => '1']);

    $order = Order::query()->sole();
    $item = $order->items()->sole();
    $operation = RegistryOperation::query()->where('type', RegistryOperationType::Renew->value)->sole();

    $response->assertRedirect(route('account.orders.show', $order->uuid));

    expect($order->status)->toBe(OrderStatus::Completed)
        ->and($order->total_cents)->toBe(1199)
        ->and($item->type)->toBe(OrderItemType::Renew)
        ->and($item->domain_id)->toBe($domain->id)
        ->and($item->cost_cents)->toBe(900)
        ->and($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->getAttribute('request')['current_expiry'])->toBe($expires->toDateString())
        ->and($domain->fresh()->expires_at->toDateString())->toBe($expires->copy()->addYear()->toDateString())
        ->and($account->creditBalanceCents())->toBe(5000 - 1199)
        ->and(AuditLog::query()->where('event', 'order.placed')->sole()->context['renews'])->toBe('oma-nimi.com');

    Notification::assertSentTo($user, OrderPlaced::class, function (OrderPlaced $notification) use ($user) {
        $lines = implode("\n", $notification->toMail($user)->introLines);

        return str_contains($lines, 'order to renew oma-nimi.com') && ! str_contains($lines, 'Registration');
    });
});

it('renews only when asked to start at once, with a payment method the customer chose', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertSee('Renew and pay')
        ->assertSee('<option value="">Choose one</option>', false)
        ->assertSee('I ask you to renew the domain at once, and I accept that my right of withdrawal ends when it is renewed.');

    $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'bank_transfer'])
        ->assertSessionHasErrorsIn('renew', ['start_now' => 'Tick the box that asks us to start at once.']);
    $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => '', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('renew', ['gateway' => 'Choose a payment method.']);

    expect(Order::query()->count())->toBe(0);

    $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'bank_transfer', 'start_now' => '1'])->assertSessionHasNoErrors();

    expect(Order::query()->sole()->agreements()->orderBy('key')->pluck('key')->all())->toBe(['our_terms', 'start_now'])
        ->and(Order::query()->sole()->agreements()->where('key', 'start_now')->value('ip_address'))->toBe('127.0.0.1');
});

it('renews by bank transfer once the payment arrives', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertRedirect(route('account.orders.show', Order::query()->sole()->uuid));

    $order = Order::query()->sole();

    expect($order->status)->toBe(OrderStatus::PendingPayment)
        ->and($this->registry->callCount('renew'))->toBe(0);

    Notification::assertSentTo($user, OrderPlaced::class, function (OrderPlaced $notification) use ($user) {
        $lines = implode("\n", $notification->toMail($user)->introLines);

        return str_contains($lines, 'The renewal starts as soon as the payment arrives.')
            && str_contains($lines, 'NDEAFIHH');
    });

    // While it waits, the domain page points to the order instead of offering a second renewal.
    $this->actingAs($user)->get(route('account.domains.show', $domain))
        ->assertSee('A renewal is waiting for payment.')
        ->assertSee(route('account.orders.show', $order->uuid), false);

    $this->actingAs($user)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('renew', ['years']);

    app(PaymentSettlement::class)->receive($order->paymentRequests()->sole(), 1199, 'RENEW-1');

    expect($order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($this->registry->callCount('renew'))->toBe(1);

    Notification::assertSentTo($user, PaymentReceived::class, function (PaymentReceived $notification) use ($user) {
        return str_contains(implode("\n", $notification->toMail($user)->introLines), 'The renewal has started');
    });
});

it('keeps the registration wording in the email for an order that registers', function () {
    [$user, $account] = clientAreaDomain($this->registry);
    $order = Order::factory()->for($account)->create(['user_id' => $user->id, 'status' => OrderStatus::Completed, 'total_cents' => 1199]);
    $order->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => Tld::query()->where('name', 'com')->sole()->id,
        'domain_name' => 'uusi.com',
        'years' => 1,
        'amount_cents' => 1199,
        'cost_cents' => 900,
        'status' => 'completed',
    ]);

    $lines = implode("\n", (new OrderPlaced($order))->toMail($user)->introLines);

    expect($lines)->toContain('We have your order for uusi.com')
        ->toContain('Registration has started')
        ->not->toContain('The renewal has started');
});

it('refuses a renewal the member may not pay for, or for a period without a price', function () {
    [$technical, , $domain] = clientAreaDomain($this->registry, role: AccountRole::Technical);

    $this->actingAs($technical)->get(route('account.domains.show', $domain))
        ->assertSee('Only the account’s owners and billing members can do this.');

    $this->actingAs($technical)->post(route('account.domains.renew', $domain), ['years' => 1, 'gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('renew', ['years']);

    [$billing, , $other] = clientAreaDomain($this->registry, 'toinen.com', AccountRole::Billing);

    // Only one-year renewal costs exist for .com in this catalogue.
    $this->actingAs($billing)->post(route('account.domains.renew', $other), ['years' => 3, 'gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('renew', ['years']);

    // Credit that doesn't cover the renewal is refused, and nothing is left behind.
    $this->actingAs($billing)->post(route('account.domains.renew', $other), ['years' => 1, 'gateway' => 'account_credit', 'start_now' => '1'])
        ->assertSessionHasErrorsIn('renew', ['years']);

    expect(Order::query()->count())->toBe(0);

    $this->actingAs($billing)->post(route('account.domains.renew', $other), ['years' => 1, 'gateway' => 'bank_transfer', 'start_now' => '1'])
        ->assertSessionHasNoErrors();

    expect(Order::query()->count())->toBe(1);
});
