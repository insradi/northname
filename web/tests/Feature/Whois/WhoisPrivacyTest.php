<?php

use App\Billing\Ledger;
use App\Checkout\Checkout;
use App\Enums\AccountRole;
use App\Enums\ContactType;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Enums\HolderChangeStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Enums\StaffRole;
use App\Filament\Resources\Domains\Pages\ViewDomain;
use App\Livewire\Storefront\CheckoutPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\RegistryDrift;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Node\Sleeper;
use App\Notifications\HolderMadePublic;
use App\Notifications\OrderPlaced;
use App\Portfolio\HolderChanges;
use App\Portfolio\TransferList;
use App\Privacy\DataExport;
use App\Registry\BackendManager;
use App\Registry\Data\ContactSet;
use App\Registry\Data\RegisterRequest;
use App\Registry\Dynadot\DynadotBackend;
use App\Registry\Pipeline\OperationCompletion;
use App\Registry\Reconciliation\DriftText;
use App\Registry\Reconciliation\RegistryDrifts;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use App\Support\Localization\Locales;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\RecordingSleeper;

/*
 * P67: whether the public record shows who holds a domain. The .com of these tests leaves it to the holder; the registries of
 * .fi and .ax have rules of their own.
 */

beforeEach(function () {
    Locales::apply('en');
    storefrontCatalogue();
    Tld::query()->where('name', 'com')->update(['supports_privacy' => true]);
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

function switchPrivacy(User $user, Domain $domain, bool $hidden, bool $agrees = false): TestResponse
{
    return test()->actingAs($user)->put(route('account.domains.privacy', $domain), ['hidden' => $hidden ? 1 : 0] + ($agrees ? ['holder_agrees' => 1] : []));
}

/**
 * A customer with credit, and these names in the cart at today's prices.
 *
 * @return array{0: User, 1: Account, 2: Cart}
 */
function privacyCart(string ...$domains): array
{
    $user = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);
    app(Ledger::class)->credit($account, 10000, LedgerEntryType::Adjustment, 'Test credit');
    $cart = Cart::query()->create(['account_id' => $account->id]);

    foreach ($domains as $domain) {
        $ending = substr($domain, strrpos($domain, '.') + 1);
        $cart->items()->create([
            'type' => OrderItemType::Register, 'tld_id' => Tld::query()->where('name', $ending)->sole()->id, 'domain_name' => $domain,
            'years' => 1, 'price_cents' => ['fi' => 1599, 'com' => 1199][$ending], 'currency' => 'EUR',
        ]);
    }

    return [$user, $account, $cart];
}

function privacyHolder(Account $account, ContactType $type): Contact
{
    return Contact::factory()->for($account)->create([
        'type' => $type, 'first_name' => 'Maija', 'last_name' => 'Meikäläinen', 'phone' => '+358401234567', 'postal_code' => '00100', 'country_code' => 'FI', 'is_default' => true,
        ...($type === ContactType::Organization
            ? ['organization' => 'Testi Oy', 'registration_number' => '2834721-7', 'registry_data' => ['fi_holder_type' => 1]]
            : ['registry_data' => ['fi_identity' => '131052-308T']]),
    ]);
}

const PRIVACY_TERMS = ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi', 'start_now'];

it('hides the holder, and shows them only when an owner says that they agree', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($owner)->get(route('account.domains.show', $domain))->assertOk()
        ->assertSee('We don’t know yet whether the public record (WHOIS) shows the holder.')
        ->assertSee('Hide the holder’s details')
        ->assertSee('Make the details public');

    switchPrivacy($owner, $domain, true)->assertRedirect(route('account.domains.show', $domain))->assertSessionHasNoErrors();
    $operation = clientAreaOperation(RegistryOperationType::SetPrivacy);

    expect($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->getAttribute('request'))->toBe(['hidden' => true])
        ->and($this->registry->isHidden('oma-nimi.com'))->toBeTrue()
        ->and($domain->refresh()->whois_privacy)->toBeTrue();

    $this->get(route('account.domains.show', $domain))
        ->assertSee('The public record (WHOIS) shows nothing about the holder.')
        ->assertSee('Holder’s details hidden')
        ->assertDontSee('Hide the holder’s details');

    // Without the holder's yes nothing happens, however the form was sent, and what is so already isn't asked for again.
    switchPrivacy($owner, $domain, false)->assertSessionHasErrorsIn('privacy', ['hidden']);
    switchPrivacy($owner, $domain, true)->assertSessionHasErrorsIn('privacy', ['hidden']);
    expect($this->registry->callCount('setPrivacy'))->toBe(1);

    switchPrivacy($owner, $domain, false, agrees: true)->assertSessionHasNoErrors();

    expect($this->registry->isHidden('oma-nimi.com'))->toBeFalse()
        ->and($domain->refresh()->whois_privacy)->toBeFalse()
        ->and(AuditLog::query()->where('event', 'domain.privacy_requested')->orderBy('id')->get()->pluck('context')->all())->toBe([
            ['domain' => 'oma-nimi.com', 'hidden' => true],
            ['domain' => 'oma-nimi.com', 'hidden' => false, 'holder_agrees' => true],
        ])
        ->and(app(DataExport::class)->for($owner)['accounts'][0]['domains'][0]['holder_hidden_in_public_record'])->toBeFalse();

    $this->get(route('account.domains.show', $domain))
        ->assertSee('Everyone can look up the holder’s name, address, email address and phone number in the public record (WHOIS).')
        ->assertDontSee('Make the details public');
});

it('lets technical members hide a holder but not show one, and billing members neither', function () {
    [$technical, , $domain] = clientAreaDomain($this->registry, role: AccountRole::Technical);
    $domain->update(['whois_privacy' => true]);

    $this->actingAs($technical)->get(route('account.domains.show', $domain))->assertOk()->assertDontSee('Make the details public');
    switchPrivacy($technical, $domain, false, agrees: true)->assertSessionHasErrorsIn('privacy', ['hidden']);

    $domain->update(['whois_privacy' => false]);
    switchPrivacy($technical, $domain, true)->assertSessionHasNoErrors();
    expect($domain->refresh()->whois_privacy)->toBeTrue();

    [$billing, , $other] = clientAreaDomain($this->registry, 'laskutus.com', AccountRole::Billing);
    switchPrivacy($billing, $other, true)->assertSessionHasErrorsIn('privacy', ['hidden']);
    expect($this->registry->callCount('setPrivacy'))->toBe(1);
});

it('waits for what is on its way, and leaves a suspended domain alone', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);

    foreach ([RegistryOperationType::SetPrivacy, RegistryOperationType::ChangeHolder] as $type) {
        $waiting = RegistryOperation::factory()->create(['domain_id' => $domain->id, 'type' => $type, 'status' => RegistryOperationStatus::Waiting]);
        switchPrivacy($owner, $domain, false, agrees: true)->assertSessionHasErrorsIn('privacy', ['hidden']);
        $waiting->delete();
    }

    $domain->update(['suspended_at' => now()]);
    switchPrivacy($owner, $domain, true)->assertSessionHasErrorsIn('privacy', ['hidden']);
    expect($this->registry->callCount('setPrivacy'))->toBe(0);
});

it('says why where there is nothing to choose, and sends nothing', function (string $name, ?bool $supports, string $why) {
    [$owner, , $domain] = clientAreaDomain($this->registry, $name);
    Tld::query()->whereKey($domain->tld_id)->update(['supports_privacy' => $supports]);

    $this->actingAs($owner)->get(route('account.domains.show', $domain))->assertOk()->assertSee($why)->assertDontSee('Hide the holder’s details');
    switchPrivacy($owner, $domain, true)->assertSessionHasErrorsIn('privacy', ['hidden']);
    expect(RegistryOperation::query()->count())->toBe(0);
})->with([
    '.fi' => ['oma-nimi.fi', null, 'There is nothing to choose here. The .fi registry publishes nothing about a private person.'],
    '.ax' => ['oma-nimi.ax', null, 'There is nothing to choose here. The .ax registry publishes nothing about a private person.'],
    'an ending that doesn’t allow it' => ['oma-nimi.com', false, 'This ending doesn’t allow WHOIS privacy.'],
    'an ending nobody has asked about yet' => ['oma-nimi.com', null, 'We don’t know yet whether this ending allows WHOIS privacy.'],
]);

it('tells a person who isn’t in the account that everyone can see their details now', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);
    $holder = $domain->contacts()->sole();
    $holder->update(['email' => 'Haltija@example.org']);

    switchPrivacy($owner, $domain, false, agrees: true);

    Notification::assertSentOnDemand(HolderMadePublic::class, function (HolderMadePublic $notice, array $channels, AnonymousNotifiable $to): bool {
        $mail = $notice->toMail($to);

        return $to->routes['mail'] === 'haltija@example.org' && $mail->subject === 'Everyone can see your details for oma-nimi.com' && str_ends_with((string) $mail->actionUrl, '/en/support');
    });

    // The owner knows, and an organisation's details aren't a person's.
    foreach ([['email' => $owner->email], ['email' => 'info@example.org', 'type' => ContactType::Organization, 'organization' => 'Testi Oy']] as $change) {
        switchPrivacy($owner, $domain, true);
        $holder->update($change);
        switchPrivacy($owner, $domain, false, agrees: true);
    }

    expect($domain->refresh()->whois_privacy)->toBeFalse()
        ->and(Notification::sent(new AnonymousNotifiable, HolderMadePublic::class)->count())->toBe(1);
});

it('starts from the kind of holder at checkout, and does what the customer decides', function () {
    [$user] = privacyCart('kauppa.com', 'kauppa.fi');

    $page = Livewire::actingAs($user)->test(CheckoutPage::class)
        ->assertSet('hidden', true)
        ->assertSee('The public record of kauppa.com will show nothing about the holder.')
        ->set('contact.type', 'organization')
        ->assertSet('hidden', false)
        ->assertSee('Everyone will be able to look up the organisation’s name and these contact details for kauppa.com.')
        ->set('contact.type', 'person')
        ->assertSet('hidden', true)
        ->set('hidden', false)
        ->assertSee('The holder has to agree to that.')
        // What the customer has decided stays, whatever else they change.
        ->set('contact.type', 'organization')
        ->set('contact.type', 'person')
        ->assertSet('hidden', false);

    // The registry of .fi doesn't ask, and an ending that forbids it says so before anybody orders.
    Tld::query()->where('name', 'com')->update(['supports_privacy' => false]);
    $page->call('$refresh')
        ->assertDontSee('Keep the holder’s details private')
        ->assertSee('WHOIS privacy isn’t possible for kauppa.com.');
});

it('sends what was decided at checkout with the order', function () {
    [$user, $account] = privacyCart('kauppa.com');
    $holder = privacyHolder($account, ContactType::Person);

    Livewire::actingAs($user)->test(CheckoutPage::class)
        ->assertSet('contactChoice', (string) $holder->id)
        ->set('hidden', false)
        ->set('accepted', array_fill_keys(PRIVACY_TERMS, true))
        ->set('gateway', PaymentGateway::AccountCredit->value)
        ->call('place')
        ->assertSet('problem', null);

    expect(Order::query()->sole()->whois_privacy)->toBeFalse()
        ->and($this->registry->isHidden('kauppa.com'))->toBeFalse();
});

it('registers a domain with its holder hidden or shown, as ordered', function (ContactType $type, ?bool $ordered, bool $hidden) {
    [$user, $account, $cart] = privacyCart('kauppa.com', 'kauppa.fi');

    $order = app(Checkout::class)->place($account, $user, $cart, privacyHolder($account, $type), PRIVACY_TERMS, PaymentGateway::AccountCredit, null, $ordered)->refresh();

    expect($order->status)->toBe(OrderStatus::Completed)
        ->and($order->whois_privacy)->toBe($ordered)
        ->and(Domain::query()->where('name', 'kauppa.com')->sole()->whois_privacy)->toBe($hidden)
        ->and($this->registry->isHidden('kauppa.com'))->toBe($hidden)
        // The .fi registry has rules of its own, so it isn't bothered.
        ->and($this->registry->isHidden('kauppa.fi'))->toBeNull()
        ->and($this->registry->callCount('setPrivacy'))->toBe(1);

    // Whoever is about to be public hears it in the confirmation, while there is time to change it.
    Notification::assertSentTo($user, OrderPlaced::class, fn (OrderPlaced $placed): bool => str_contains(
        implode("\n", $placed->toMail($user)->introLines),
        'phone number to everyone for kauppa.com. You can hide them on the domain’s page.',
    ) === ($ordered === false));
})->with([
    'a person nobody asked' => [ContactType::Person, null, true],
    'a person who wants to be found' => [ContactType::Person, false, false],
    'an organisation nobody asked' => [ContactType::Organization, null, false],
    'an organisation as it starts' => [ContactType::Organization, false, false],
    'an organisation that hides' => [ContactType::Organization, true, true],
]);

it('takes a new domain from Dynadot as it is: hidden, locked, and on Dynadot’s nameservers', function () {
    app(SettingsRepository::class)->set('registries', 'dynadot_api_key', 'SANDBOX-KEY-1234567890', null, secret: true);
    app(SettingsRepository::class)->set('registries', 'dynadot_sandbox', true, null);
    app()->instance(Sleeper::class, new RecordingSleeper);
    $asked = [];
    Http::fake(function (Request $request) use (&$asked) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $asked[] = $query['command'];

        // As its sandbox answered on 2026-12-23, one nameserver listed twice.
        return Http::response(['Answer' => ['ResponseCode' => 0, 'Status' => 'success'] + match ($query['command']) {
            'create_contact' => ['CreateContactContent' => ['ContactId' => 4516]],
            'domain_info' => ['DomainInfo' => [
                'Name' => 'kauppa.com', 'Expiration' => (string) now()->addYear()->getTimestampMs(), 'Registration' => (string) now()->getTimestampMs(),
                'NameServerSettings' => ['Type' => 'Name Servers', 'NameServers' => [['ServerName' => 'ns1.dynadot.com'], ['ServerName' => 'ns1.dynadot.com']]],
                'Locked' => 'yes', 'Privacy' => 'full', 'Status' => 'active',
            ]],
            default => ['Expiration' => (string) now()->addYear()->getTimestampMs()],
        }]);
    });
    [, $account] = privacyCart();
    $domain = Domain::factory()->for($account)->create([
        'tld_id' => Tld::query()->where('name', 'com')->sole()->id, 'name' => 'kauppa.com', 'unicode_name' => 'kauppa.com', 'status' => DomainStatus::Provisioning, 'transfer_lock' => false,
    ]);
    $domain->contacts()->attach(privacyHolder($account, ContactType::Organization)->id, ['role' => DomainContactRole::Registrant->value]);
    $operation = RegistryOperation::factory()->create([
        'domain_id' => $domain->id, 'type' => RegistryOperationType::Register, 'status' => RegistryOperationStatus::Queued, 'backend' => RegistryBackend::Dynadot, 'request' => ['domain' => 'kauppa.com', 'years' => 1],
    ]);

    // Dynadot itself this time, not the fake registry.
    $real = app(DynadotBackend::class);
    app(OperationCompletion::class)->succeeded($operation, $real->register(new RegisterRequest('kauppa.com', 1, ContactSet::fromDomain($domain))));

    expect($domain->refresh()->status)->toBe(DomainStatus::Active)
        ->and($domain->transfer_lock)->toBeTrue()
        ->and($domain->nameservers()->pluck('hostname')->all())->toBe(['ns1.dynadot.com'])
        ->and($asked)->toBe(['create_contact', 'register', 'domain_info'])
        // Then the organisation's default: shown.
        ->and(clientAreaOperation(RegistryOperationType::SetPrivacy)->getAttribute('request'))->toBe(['hidden' => false]);
});

it('settles it for a domain that comes from another registrar too', function () {
    TldCost::factory()->for(Tld::query()->where('name', 'com')->sole())->create(['action' => PriceAction::Transfer, 'years' => 1, 'cost_cents' => 900]);
    [$user, $account] = privacyCart();
    $this->registry->transferable('tulee.com', 'Koodi-1');
    $this->actingAs($user);
    app(TransferList::class)->toCart('tulee.com Koodi-1', $account);

    app(Checkout::class)->place($account, $user, $account->fresh()->cart ?? Cart::query()->where('account_id', $account->id)->sole(), privacyHolder($account, ContactType::Person), PRIVACY_TERMS, PaymentGateway::AccountCredit, null, false);
    expect($this->registry->callCount('setPrivacy'))->toBe(0);

    $this->registry->completeTransfer('tulee.com');
    $this->artisan('registry:poll-transfers')->assertSuccessful();

    expect($this->registry->isHidden('tulee.com'))->toBeFalse()
        ->and(Domain::query()->where('name', 'tulee.com')->sole()->whois_privacy)->toBeFalse();
});

it('asks the registry how things are when it couldn’t do it, instead of guessing', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);
    $this->registry->hides('oma-nimi.com')->failNext('setPrivacy', RegistryError::permanent('dynadot_error', 'Dynadot refused set_privacy.'));

    switchPrivacy($owner, $domain, false, agrees: true);

    expect(clientAreaOperation(RegistryOperationType::SetPrivacy)->status)->toBe(RegistryOperationStatus::Failed)
        ->and($domain->refresh()->whois_privacy)->toBeTrue();
    Notification::assertNotSentTo(new AnonymousNotifiable, HolderMadePublic::class);
});

it('hides a person before the registry hears who they are, and leaves an organisation’s choice alone', function () {
    [$owner, $account, $domain] = clientAreaDomain($this->registry);
    $domain->update(['whois_privacy' => false]);
    $calls = fn (): array => array_values(array_intersect(array_column($this->registry->calls(), 'method'), ['setPrivacy', 'changeHolder']));
    $giveTo = fn (Contact $holder) => app(HolderChanges::class)->ask($domain->refresh(), $owner, $holder, 'password', null)->refresh();

    $giveTo(Contact::factory()->for($account)->create());

    expect($calls())->toBe(['setPrivacy', 'changeHolder'])
        ->and($this->registry->isHidden('oma-nimi.com'))->toBeTrue()
        ->and($domain->refresh()->whois_privacy)->toBeTrue();

    $domain->update(['whois_privacy' => false]);
    $company = Contact::factory()->organization()->for($account)->create();
    $giveTo($company);

    expect($calls())->toBe(['setPrivacy', 'changeHolder', 'changeHolder'])
        ->and($domain->refresh()->whois_privacy)->toBeFalse();

    // If they can't be hidden, they don't become the holder either.
    $this->registry->failNext('setPrivacy', RegistryError::permanent('dynadot_error', 'Dynadot refused set_privacy.'));
    $change = $giveTo(Contact::factory()->for($account)->create());

    expect($change->status)->toBe(HolderChangeStatus::Failed)
        ->and(HolderChanges::present($domain)?->id)->toBe($company->id)
        ->and($this->registry->callCount('changeHolder'))->toBe(2);
});

it('lets support staff hide a holder who asks for it, and never show one', function () {
    [, , $domain] = clientAreaDomain($this->registry);
    $domain->update(['whois_privacy' => false]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = fn () => Livewire::test(ViewDomain::class, ['record' => $domain->getRouteKey()]);

    $this->actingAs(User::factory()->staff(StaffRole::Finance)->withAppAuthentication()->create());
    $page()->assertSee('Off: the holder is public')->assertActionHidden('hideHolder');

    $this->actingAs(User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create());
    $page()->callAction('hideHolder', ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $page()->callAction('hideHolder', ['reason' => 'SR-000042, from the holder’s own address'])->assertHasNoActionErrors();

    expect($domain->refresh()->whois_privacy)->toBeTrue()
        ->and(AuditLog::query()->where('event', 'domain.privacy_requested')->sole()->context['reason'] ?? null)->toBe('SR-000042, from the holder’s own address');

    $page()->assertSee('On: the holder is hidden')->assertActionHidden('hideHolder');
});

it('learns from the registry what nobody knew here, and reports what somebody changed there', function () {
    config(['northname.reconciliation.list_accounts' => ['dynadot']]);
    [, , $domain] = clientAreaDomain($this->registry);
    $this->registry->hides('oma-nimi.com')->setLock('oma-nimi.com', true);

    $this->artisan('registry:reconcile')->assertSuccessful();

    expect($domain->refresh()->whois_privacy)->toBeTrue()
        ->and(RegistryDrift::query()->count())->toBe(0);

    $this->registry->hides('oma-nimi.com', false);
    $this->artisan('registry:reconcile')->assertSuccessful();
    $drift = RegistryDrift::query()->sole();

    expect($drift->field)->toBe(DriftField::Privacy)
        ->and(DriftText::ours($drift))->toBe('On: the holder is hidden')
        ->and(DriftText::theirs($drift))->toBe('Off: the holder is public')
        ->and($domain->refresh()->whois_privacy)->toBeTrue();

    app(RegistryDrifts::class)->accept($drift, User::factory()->staff()->create());
    expect($domain->refresh()->whois_privacy)->toBeFalse();
});

it('says on the page of the domain rules how it works, and which endings don’t allow it', function () {
    foreach (['us', 'xn--fiqs8s'] as $name) {
        Tld::factory()->create(['name' => $name, 'backend' => RegistryBackend::Dynadot, 'supports_privacy' => false]);
    }

    $this->get('/en/domain-rules')->assertOk()
        ->assertSee('id="privacy"', false)
        ->assertSee('.us, .中国')
        ->assertSee('The .fi registry publishes nothing about a private person.')
        ->assertSee('Messages sent there come to us, and we pass them on to the holder')
        ->assertDontSee('OVHcloud keeps');
    $this->get('/en')->assertOk()->assertSee('WHOIS privacy');
    $this->get('/en/prices')->assertOk()->assertSee('WHOIS privacy is free for every ending that allows it.');

    // A shop that sells no ending with it says nothing about it.
    Tld::query()->update(['supports_privacy' => null]);
    $this->get('/en/domain-rules')->assertOk()->assertDontSee('id="privacy"', false);
    $this->get('/en')->assertOk()->assertDontSee('WHOIS privacy');
    $this->get('/en/prices')->assertOk()->assertDontSee('WHOIS privacy');
});
