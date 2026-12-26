<?php

use App\Checkout\Checkout;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CheckoutPage;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Account;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use App\Storefront\DomainSearchService;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P72: a first-year price is never shown on its own. Every registration price comes with what a year costs
 * afterwards, and an ending without a renewal price can't be bought at all.
 */

beforeEach(function () {
    storefrontCatalogue();
    app(BackendManager::class)->fake();
    Notification::fake();

    // Bank transfer, so an order can be placed in the last test.
    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'bank_account_name', 'Northname', null);
    $settings->set('payments', 'bank_iban', 'FI21 1234 5600 0007 85', null);
    $settings->set('payments', 'bank_bic', 'NDEAFIHH', null);
});

function customerWithCart(string $domain = 'uusinta.fi'): array
{
    $user = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($user->id, ['role' => 'owner']);
    // A Finnish person needs an identity code for .fi (P30).
    Contact::factory()->for($account)->create([
        'is_default' => true,
        'country_code' => 'FI',
        'postal_code' => '00100',
        'phone' => '+358401234567',
        'registry_data' => ['fi_identity' => '031294-311W'],
    ]);

    $ending = substr($domain, strrpos($domain, '.') + 1);
    $cart = Cart::query()->create(['account_id' => $account->id]);
    $cart->items()->create([
        'type' => OrderItemType::Register,
        'tld_id' => Tld::query()->where('name', $ending)->sole()->id,
        'domain_name' => $domain,
        'years' => 1,
        'price_cents' => 1599,
        'currency' => 'EUR',
    ]);

    return [$user, $account];
}

it('prices the renewal of every available search result', function () {
    $outcome = app(DomainSearchService::class)->search('uusinta');
    $available = collect($outcome->results)->firstWhere('status', 'available');

    expect($available)->not->toBeNull()
        ->and($available->renewalCents)->not->toBeNull()
        ->and($available->canBeOrdered())->toBeTrue()
        ->and($available->toArray())->toHaveKey('renewal_cents');
});

it('shows "then …/yr" beside the first-year price in search results', function () {
    Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'uusinta')
        ->call('search')
        ->call('resolve')
        ->assertSee('then')
        ->assertSee('/yr');
});

it('refuses to sell an ending whose renewal has no price', function () {
    // .fi keeps its registration price but loses the renewal one.
    Tld::query()->where('name', 'fi')->sole()->costs()->where('action', PriceAction::Renew)->delete();

    $outcome = app(DomainSearchService::class)->search('uusinta');
    $fi = collect($outcome->results)->firstWhere('tld', 'fi');

    expect($fi->renewalCents)->toBeNull()
        ->and($fi->canBeOrdered())->toBeFalse();

    Livewire::test(DomainSearch::class, ['locale' => 'en'])
        ->set('query', 'uusinta')
        ->call('search')
        ->call('resolve')
        ->call('toggle', 'uusinta.fi');

    expect(Cart::query()->count())->toBe(0);
});

it('shows the renewal price in the cart and at checkout', function () {
    [$user] = customerWithCart();

    Livewire::actingAs($user)->test(CartPage::class, ['locale' => 'en'])
        ->assertSee('then')
        ->assertSee('/yr');

    Livewire::actingAs($user)->test(CheckoutPage::class, ['locale' => 'en'])
        ->assertSee('then')
        ->assertSee('/yr');
});

it('shows the renewal price on the order page and in the order email', function () {
    [$user, $account] = customerWithCart('sahkoposti.fi');
    $cart = Cart::query()->where('account_id', $account->id)->sole();

    $order = app(Checkout::class)->place(
        $account,
        $user,
        $cart,
        $account->contacts()->sole(),
        ['our_terms', 'traficom_fi', 'start_now'],
        PaymentGateway::BankTransfer,
    );

    $this->actingAs($user)->get(route('account.orders.show', $order->uuid))
        ->assertOk()
        ->assertSee('then');

    $mail = (new OrderPlaced($order))->toMail($user);

    expect(implode("\n", $mail->introLines))->toContain('renews at');
});
