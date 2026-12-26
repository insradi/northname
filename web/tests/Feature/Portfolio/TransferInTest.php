<?php

use App\Billing\Ledger;
use App\Checkout\Checkout;
use App\Checkout\CheckoutProblem;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\DomainStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\RegistryOperationType;
use App\Enums\RoundingMode;
use App\Livewire\ClientArea\OrderItems;
use App\Livewire\ClientArea\TransferIn;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CheckoutPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\HolderChange;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Notifications\OrderFinished;
use App\Notifications\OrderItemRefunded;
use App\Notifications\OrderPlaced;
use App\Portfolio\TransferList;
use App\Registry\BackendManager;
use App\Registry\Data\Nameserver;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P66: domains that come from another registrar. Pasted with their codes, ordered like registrations, moved one by one: the
 * price of one that can't come goes back, and the others come all the same.
 */

beforeEach(function () {
    Locales::apply('en');
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();

    // .com comes with a year (11,99 €); .fi and .ax take nothing and add nothing, and neither does the shop.
    foreach (['com' => 900, 'fi' => 0, 'ax' => 0] as $ending => $cost) {
        TldCost::factory()->for(ending($ending))->create(['action' => PriceAction::Transfer, 'years' => 1, 'cost_cents' => $cost]);
    }

    foreach (['fi', 'ax'] as $ending) {
        PriceRule::create([
            'tld_id' => ending($ending)->id, 'action' => PriceAction::Transfer, 'markup_percent_bp' => 0, 'markup_fixed_cents' => 0,
            'minimum_margin_cents' => 0, 'rounding' => RoundingMode::None, 'is_active' => true,
        ]);
    }

    $this->user = User::factory()->create();
    $this->account = Account::factory()->create();
    $this->account->users()->attach($this->user->id, ['role' => AccountRole::Owner->value]);
    $this->holder = Contact::factory()->for($this->account)->create([
        'type' => ContactType::Organization, 'organization' => 'Testi Oy', 'registration_number' => '2834721-7', 'phone' => '+358401234567',
        'postal_code' => '00100', 'country_code' => 'FI', 'registry_data' => ['fi_holder_type' => 1], 'is_default' => true,
    ]);
    app(Ledger::class)->credit($this->account, 10000, LedgerEntryType::Adjustment, 'Test credit');
});

function ending(string $name): Tld
{
    return Tld::query()->where('name', $name)->sole();
}

const TRANSFER_TERMS = ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi', 'ax_regulation', 'start_now'];

/**
 * The pasted domains, ordered and paid from the account's credit.
 */
function transferOrder(string $list, ?PaymentGateway $gateway = PaymentGateway::AccountCredit): Order
{
    test()->actingAs(test()->user);
    app(TransferList::class)->toCart($list, test()->account);

    return app(Checkout::class)
        ->place(test()->account, test()->user, Cart::query()->where('account_id', test()->account->id)->sole(), test()->holder, TRANSFER_TERMS, $gateway)
        ->refresh();
}

it('parts the name from its code however the two are written', function (string $line, string $name, string $code) {
    expect(TransferList::split($line))->toBe([$name, $code]);
})->with([
    ['example.com aB3-xY7!q', 'example.com', 'aB3-xY7!q'],
    ["  example.com\taB3-xY7!q  ", 'example.com', 'aB3-xY7!q'],
    ['example.com,aB3', 'example.com', 'aB3'],
    ['example.com; aB3', 'example.com', 'aB3'],
    // Codes have punctuation of their own, also at their start.
    ['example.com ,aB3,;x', 'example.com', ',aB3,;x'],
    ['example.com,;aB3', 'example.com', ';aB3'],
    ['example.com', 'example.com', ''],
    ['example.com,', 'example.com', ''],
]);

it('puts the good lines in the cart with their codes, and leaves the others in the box with the reason', function () {
    Domain::factory()->for($this->account)->for(ending('com'))->create(['name' => 'oma.com', 'unicode_name' => 'oma.com']);
    Domain::factory()->for(ending('com'))->create(['name' => 'muiden.com', 'unicode_name' => 'muiden.com']);

    $page = Livewire::actingAs($this->user)->test(TransferIn::class)
        ->set('list', "hyva.com aB3-xY7!q\n\nHyvä.fi, avain 1\nhyvä.fi Avain-1\nilman.com\noma.com koodi\nmuiden.com koodi\nouto.zz koodi\nei nimi")
        ->call('takeOver')
        ->assertDispatched('cart-updated')
        ->assertSet('added', ['hyva.com', 'hyvä.fi'])
        ->assertSee('hyva.com, hyvä.fi are in your cart.');

    expect(array_column($page->get('problems'), 'problem'))->toBe([
        'A transfer code has no spaces in it. Write one domain a line.',
        'Write the transfer code after the name.',
        'oma.com is in this account already.',
        'muiden.com is with us already, in another account. Its owner can move it to yours from their list of domains, without a code.',
        'We can’t take over .zz domains.',
        'That isn’t a domain name.',
    ])->and($page->get('list'))->toBe("Hyvä.fi, avain 1\nilman.com\noma.com koodi\nmuiden.com koodi\nouto.zz koodi\nei nimi");

    $items = Cart::query()->sole()->items()->orderBy('id')->get();

    expect($items->pluck('domain_name')->all())->toBe(['hyva.com', 'xn--hyv-sla.fi'])
        ->and($items->pluck('price_cents')->all())->toBe([1199, 0])
        ->and($items->pluck('years')->all())->toBe([1, null])
        ->and($items->first()->transfer_code)->toBe('aB3-xY7!q')
        // Encrypted where it is stored, and never in what a page gets to see.
        ->and((string) DB::table('cart_items')->where('domain_name', 'hyva.com')->value('transfer_code'))->not->toContain('aB3-xY7!q')
        ->and($items->first()->toArray())->not->toHaveKey('transfer_code');

    // The same domain again takes the newer code.
    $page->set('list', 'hyva.com Uusi-koodi')->call('takeOver')->assertSet('list', '')->assertSee('hyva.com is in your cart.');
    expect(Cart::query()->sole()->items()->where('domain_name', 'hyva.com')->sole()->transfer_code)->toBe('Uusi-koodi');

    Livewire::actingAs($this->user)->test(CartPage::class)->assertSee('hyva.com')->assertDontSee('Uusi-koodi');
});

it('refuses an empty box, too long a list, and a member who may not order', function () {
    $page = Livewire::actingAs($this->user)->test(TransferIn::class);

    $page->set('list', " \n ")->call('takeOver')->assertSee('Write at least one domain and its transfer code.');
    $page->set('list', implode("\n", array_map(fn (int $i): string => "nimi{$i}.com koodi", range(1, 101))))->call('takeOver')->assertSee('Paste at most 100 lines at a time.');

    $technical = User::factory()->create();
    $this->account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    Livewire::actingAs($technical)->test(TransferIn::class)->set('list', 'hyva.com koodi')->call('takeOver')->assertSee('Only the account’s owners and billing members can do this.');

    expect(Cart::query()->count())->toBe(0);
});

it('moves each domain by itself, and refunds only those that can’t come', function () {
    $this->registry->transferable('tulee.com', 'Oikea-1')->transferable('jaa.com', 'Oikea-2')->transferable('tulee-myos.com', 'Oikea-3');

    $order = transferOrder("tulee.com Oikea-1\njaa.com Vaara\ntulee-myos.com Oikea-3");

    // Paid: 3 × 11,99 €. One code was wrong, so one is failed and refunded at once; the others are on their way.
    expect($order->total_cents)->toBe(3597)
        ->and($order->status)->toBe(OrderStatus::Provisioning)
        ->and($order->items()->orderBy('id')->get()->map(fn (OrderItem $item): string => $item->status->value)->all())->toBe(['provisioning', 'failed', 'provisioning'])
        ->and($this->account->creditBalanceCents())->toBe(10000 - 3597 + 1199)
        ->and(Domain::query()->where('name', 'jaa.com')->sole()->status)->toBe(DomainStatus::Failed)
        ->and(Domain::query()->where('name', 'tulee.com')->sole()->status)->toBe(DomainStatus::TransferPending);

    Notification::assertSentTo($this->user, OrderItemRefunded::class);
    Notification::assertNotSentTo($this->user, OrderFinished::class);

    // A code never stays longer than it is needed, nor in what staff see of the registry's work.
    expect(DB::table('order_items')->whereNotNull('transfer_code')->count())->toBe(0)
        ->and(Domain::query()->where('name', 'jaa.com')->sole()->auth_code)->toBeNull()
        ->and((string) RegistryOperation::query()->get()->toJson())->not->toContain('Oikea-1')->not->toContain('Vaara');

    Livewire::actingAs($this->user)->test(OrderItems::class, ['of' => $order])
        ->assertSee('1 of 3 done.')
        ->assertSee('Waiting for the other registrar')
        ->assertSee('Not done, and refunded');

    $this->registry->completeTransfer('tulee.com');
    $this->artisan('registry:poll-transfers')->assertSuccessful();
    expect($order->refresh()->status)->toBe(OrderStatus::Provisioning);

    $this->registry->completeTransfer('tulee-myos.com');
    $this->travel(61)->minutes();
    $this->artisan('registry:poll-transfers')->assertSuccessful();

    $domain = Domain::query()->where('name', 'tulee.com')->sole();

    expect($order->refresh()->status)->toBe(OrderStatus::PartiallyFailed)
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->account_id)->toBe($this->account->id)
        ->and($domain->auth_code)->toBeNull()
        ->and($domain->contacts()->first()?->id)->toBe($this->holder->id);

    Notification::assertSentToTimes($this->user, OrderFinished::class, 1);
    Notification::assertSentTo($this->user, OrderFinished::class, function (OrderFinished $notice): bool {
        $lines = implode("\n", $notice->toMail($this->user)->introLines);

        return str_contains($lines, 'tulee.com has moved to Northname, and is registered until')
            && str_contains($lines, 'This one could not be done: jaa.com')
            && str_contains($lines, 'back on your account credit');
    });
});

it('learns from the registry what a domain that has arrived is like', function () {
    $this->registry->transferable('tulee.com', 'Oikea-1');
    transferOrder('tulee.com Oikea-1');

    $this->registry->completeTransfer('tulee.com');
    $this->registry->setNameservers('tulee.com', [new Nameserver('ns1.muualla.net'), new Nameserver('ns2.muualla.net')]);
    $this->artisan('registry:poll-transfers')->assertSuccessful();

    $domain = Domain::query()->where('name', 'tulee.com')->sole();

    // Whose website works before the move works after it: nothing is changed, only read.
    expect($domain->nameservers()->pluck('hostname')->all())->toBe(['ns1.muualla.net', 'ns2.muualla.net'])
        ->and($domain->expires_at?->toDateString())->toBe($this->registry->expiryOf('tulee.com')?->toDateString())
        ->and(DnsZone::query()->count())->toBe(0)
        // A gTLD's holder goes with the transfer.
        ->and(HolderChange::query()->count())->toBe(0);
});

it('carries out an order that costs nothing at once, without a payment or an invoice', function () {
    $this->registry->transferable('ilmainen.fi', 'Avain-1');

    Livewire::actingAs($this->user)->test(TransferIn::class)->set('list', 'ilmainen.fi Avain-1')->call('takeOver');
    Livewire::actingAs($this->user)->test(CheckoutPage::class)
        ->assertSee('There is nothing to pay. We start as soon as you order.')
        ->assertSee('Keeps its expiry date')
        ->assertDontSee('Order and pay')
        ->set('accepted', array_fill_keys(['our_terms', 'traficom_fi', 'start_now'], true))
        ->call('place')
        ->assertSet('problem', null);

    $order = Order::query()->sole();

    expect($order->total_cents)->toBe(0)
        ->and($order->status)->toBe(OrderStatus::Provisioning)
        ->and($order->paymentRequests()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe(0)
        ->and($order->items()->sole()->years)->toBeNull();

    Notification::assertSentTo($this->user, OrderPlaced::class, fn (OrderPlaced $notice): bool => str_contains(implode("\n", $notice->toMail($this->user)->introLines), 'There is nothing to pay. We have started'));

    // Nothing was paid, so no refund says that it failed: the order's own email does.
    $this->registry->rejectTransfer('ilmainen.fi');
    $this->artisan('registry:poll-transfers')->assertSuccessful();

    expect($order->refresh()->status)->toBe(OrderStatus::Failed);
    Notification::assertNotSentTo($this->user, OrderItemRefunded::class);
    Notification::assertSentTo($this->user, OrderFinished::class, function (OrderFinished $notice): bool {
        $mail = $notice->toMail($this->user);

        return str_contains($mail->subject, 'could not be carried out') && ! str_contains(implode("\n", $mail->introLines), 'back on your account credit');
    });

    $this->actingAs($this->user)->get(route('account.orders.show', $order->uuid))->assertOk()->assertSee('ilmainen.fi')->assertDontSee('Paid from');
});

it('gives a .fi domain that has arrived the holder it was ordered for, or waits for the key of the one it had', function () {
    $this->registry->transferable('sama.fi', 'Avain-1')->transferable('toinen.fi', 'Avain-2');
    transferOrder("sama.fi Avain-1\ntoinen.fi Avain-2");

    $this->registry->completeTransfer('sama.fi');
    $this->registry->completeTransfer('toinen.fi');
    // Traficom's record of the second one names somebody else, whose key it wants.
    $this->registry->needsHolderKey('toinen.fi', 'Haltija-9');
    $this->artisan('registry:poll-transfers')->assertSuccessful();

    $changes = HolderChange::query()->with('domain')->get()->keyBy(fn (HolderChange $change): string => (string) $change->domain?->name);

    expect($changes['sama.fi']->status)->toBe(HolderChangeStatus::Done)
        ->and($this->registry->holderOf('sama.fi'))->toBe($this->holder->displayName())
        ->and($changes['toinen.fi']->status)->toBe(HolderChangeStatus::NeedsKey)
        ->and($changes['toinen.fi']->getAttribute('requested_by'))->toBeNull()
        ->and(Domain::query()->where('name', 'toinen.fi')->sole()->status)->toBe(DomainStatus::Active);
});

it('won’t take over a name nobody has, nor register one somebody has', function () {
    $this->registry->transferable('varattu.com', 'Koodi');
    $this->actingAs($this->user);
    app(TransferList::class)->toCart('vapaa.com Koodi', $this->account);
    $cart = Cart::query()->sole();

    expect(fn () => app(Checkout::class)->place($this->account, $this->user, $cart, $this->holder, TRANSFER_TERMS, PaymentGateway::AccountCredit))
        ->toThrow(CheckoutProblem::class, 'Nobody has vapaa.com');
    expect($cart->items()->count())->toBe(0)
        ->and(Order::query()->count())->toBe(0);
});

it('orders a name again that was here before, in this account or another', function () {
    $this->registry->transferable('palaa.com', 'Koodi-1')->transferable('vaihtaa.com', 'Koodi-2');
    $own = Domain::factory()->for($this->account)->for(ending('com'))->create(['name' => 'palaa.com', 'unicode_name' => 'palaa.com', 'status' => DomainStatus::TransferredOut, 'registry_id' => 'OLD']);
    $theirs = Domain::factory()->for(ending('com'))->create(['name' => 'vaihtaa.com', 'unicode_name' => 'vaihtaa.com', 'status' => DomainStatus::Deleted]);
    $own->contacts()->attach(Contact::factory()->for($this->account)->create()->id, ['role' => 'registrant']);

    $order = transferOrder("palaa.com Koodi-1\nvaihtaa.com Koodi-2");
    $new = Domain::query()->where('name', 'vaihtaa.com')->sole();

    expect($order->items()->where('status', OrderItemStatus::Provisioning->value)->count())->toBe(2)
        // Its old record starts anew …
        ->and($own->refresh()->status)->toBe(DomainStatus::TransferPending)
        ->and($own->left_at)->toBeNull()
        ->and($own->registry_id)->not->toBe('OLD')
        ->and($own->contacts()->pluck('contacts.id')->unique()->all())->toBe([$this->holder->id])
        // … and somebody else's makes way for a new one.
        ->and($new->id)->not->toBe($theirs->id)
        ->and($new->account_id)->toBe($this->account->id)
        ->and(AuditLog::query()->where('event', 'domain.record_made_way')->sole()->account_id)->toBe($theirs->account_id);
});

it('leaves a name whose zone is still on our DNS to a person', function () {
    $theirs = Domain::factory()->for(ending('com'))->create(['name' => 'vyohyke.com', 'unicode_name' => 'vyohyke.com', 'status' => DomainStatus::Deleted]);
    DnsZone::query()->create(['account_id' => $theirs->account_id, 'domain_id' => $theirs->id, 'name' => 'vyohyke.com']);
    $this->actingAs($this->user);

    $result = app(TransferList::class)->toCart('vyohyke.com Koodi', $this->account);

    expect($result['added'])->toBe([])
        ->and($result['problems'][0]['problem'])->toContain('can’t be ordered online yet')
        ->and(Domain::query()->whereKey($theirs->id)->exists())->toBeTrue();
});

it('orders registrations and transfers together, and asks for both', function () {
    $this->registry->transferable('siirtyy.com', 'Koodi');
    $this->actingAs($this->user);
    app(TransferList::class)->toCart('siirtyy.com Koodi', $this->account);
    Cart::query()->sole()->items()->create(['type' => OrderItemType::Register, 'tld_id' => ending('com')->id, 'domain_name' => 'uusi.com', 'years' => 1, 'price_cents' => 1199, 'currency' => 'EUR']);

    $order = app(Checkout::class)->place($this->account, $this->user, Cart::query()->sole(), $this->holder, TRANSFER_TERMS, PaymentGateway::AccountCredit)->refresh();

    expect(Domain::query()->where('name', 'uusi.com')->sole()->status)->toBe(DomainStatus::Active)
        ->and(Domain::query()->where('name', 'siirtyy.com')->sole()->status)->toBe(DomainStatus::TransferPending)
        ->and($order->status)->toBe(OrderStatus::Provisioning)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::Transfer->value)->count())->toBe(1)
        ->and($this->registry->expiryOf('uusi.com')?->toDateString())->toBe(CarbonImmutable::now()->addYear()->toDateString());
});
