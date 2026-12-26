<?php

use App\ClientArea\HolderDataReminders;
use App\ClientArea\HolderDetails;
use App\ClientArea\HolderEmails;
use App\Enums\AbuseCategory;
use App\Enums\AccountRole;
use App\Enums\PriceAction;
use App\Enums\RegistryOperationStatus;
use App\Enums\StaffRole;
use App\Filament\Resources\Domains\Pages\ViewDomain;
use App\Models\AbuseReport;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\DataConfirmation;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Notifications\ConfirmYourDetails;
use App\Notifications\VerifyHolderEmail;
use App\Registry\BackendManager;
use Filament\Facades\Filament;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P53: what the registries and ICANN ask of Northname as a registrar and reseller. Holder details are shown once a
 * year to be confirmed or corrected (WDRP, Act 917/2014 § 170, M68 § 3.4), a .fi or .ax holder's email is checked to
 * work, prices and reminder methods are published (ERRP), and requests for registration data have a way in.
 */

beforeEach(function () {
    $this->freezeTime();
    $this->registry = app(BackendManager::class)->fake();
});

/**
 * A customer owning an account with one domain registered a year ago, whose holder has an email of their own.
 *
 * @return array{0: User, 1: Account, 2: Domain, 3: Contact}
 */
function holderAccount(): array
{
    storefrontCatalogue();
    [$owner, $account, $domain] = clientAreaDomain(test()->registry);
    Domain::query()->whereKey($domain->id)->update(['created_at' => now()->subYear()]);

    return [$owner, $account, $domain, $domain->contacts()->sole()];
}

it('asks each account once a year to confirm its holder details, and keeps what it showed', function () {
    Notification::fake();
    [$owner, $account, , $holder] = holderAccount();

    $this->artisan('details:yearly')->assertSuccessful();

    $request = DataConfirmation::query()->sole();

    expect($request->account_id)->toBe($account->id)
        ->and($request->getAttribute('recipients'))->toBe(2)
        ->and($request->shown[0]['domains'])->toBe(['oma-nimi.com'])
        ->and($request->shown[0]['email'])->toBe($holder->email)
        ->and((string) json_encode($request->shown))->not->toContain('fi_identity')
        ->and(AuditLog::query()->where('event', 'contact.details_reminder_sent')->exists())->toBeTrue();

    Notification::assertSentTo($owner, ConfirmYourDetails::class, fn (ConfirmYourDetails $notice): bool => $notice->forOwners && count($notice->holders) === 1);
    Notification::assertSentOnDemand(ConfirmYourDetails::class, fn (ConfirmYourDetails $notice, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === mb_strtolower($holder->email) && ! $notice->forOwners);

    // Not again within the year; again once it has passed.
    $this->artisan('details:yearly');
    expect(DataConfirmation::query()->count())->toBe(1);

    $this->travel(366)->days();
    $this->artisan('details:yearly');
    expect(DataConfirmation::query()->count())->toBe(2);
});

it('leaves a domain that has just come from another registrar for a year, however old it is', function () {
    Notification::fake();
    [, , $domain] = holderAccount();
    Domain::query()->whereKey($domain->id)->update(['registered_at' => now()->subYears(9), 'created_at' => now()->subDay()]);

    $this->artisan('details:yearly')->assertSuccessful();
    expect(DataConfirmation::query()->count())->toBe(0);

    $this->travel(365)->days();
    $this->artisan('details:yearly')->assertSuccessful();
    expect(DataConfirmation::query()->count())->toBe(1);
});

it('confirms the details through the emailed link: the whole account for owners, their own for a holder', function () {
    [, $account, , $holder] = holderAccount();
    $reminders = app(HolderDataReminders::class);
    $request = $reminders->send($account);

    expect($request)->not->toBeNull();

    // Opening the link changes nothing; the button confirms.
    $this->get($reminders->link($request))->assertOk()->assertSee($holder->email);
    expect($request->refresh()->confirmed_at)->toBeNull();

    $this->post($reminders->link($request))->assertOk()->assertSee('The holder details are confirmed');
    expect($request->refresh()->confirmed_at)->not->toBeNull()
        ->and($holder->refresh()->details_confirmed_at)->not->toBeNull()
        ->and($holder->email_verified_at)->toBeNull();

    // The holder's own link also shows that their address works.
    $this->post($reminders->link($request, $holder))->assertOk();
    expect($holder->refresh()->email_verified_at)->not->toBeNull();

    // A link that was changed on the way does nothing.
    $this->get(route('details.show', ['confirmation' => $request->uuid]))->assertForbidden();
});

it('lets owners correct the address and phone, and sends them to the registry of every domain the holder holds', function () {
    [$owner, $account, $domain, $holder] = holderAccount();
    $corrected = ['phone' => '+358 50 765 4321', 'address_line1' => 'Uusikatu 2', 'postal_code' => '00200', 'city' => 'Helsinki'];

    $this->actingAs($owner)->get('/account/holders')->assertOk()->assertSee($holder->email);

    $this->put(route('account.holders.update', $holder), $corrected + ['first_name' => 'Someone Else'])
        ->assertRedirect(route('account.holders'));

    $holder->refresh();

    expect($holder->phone)->toBe('+358507654321')
        ->and($holder->address_line1)->toBe('Uusikatu 2')
        ->and($holder->first_name)->not->toBe('Someone Else')
        ->and(RegistryOperation::query()->where('type', 'set_contacts')->where('domain_id', $domain->id)->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and(AuditLog::query()->where('event', 'contact.corrected')->exists())->toBeTrue();

    // A mistake stays with that holder's form.
    $this->put(route('account.holders.update', $holder), ['phone' => 'abc'] + $corrected)
        ->assertSessionHasErrors('phone', null, 'holder'.$holder->id);

    // Only owners correct.
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($technical)->put(route('account.holders.update', $holder), $corrected)
        ->assertSessionHasErrors('holder', null, 'holder'.$holder->id);
});

it('lets support staff correct the same holder’s name or email on request, and checks a new .fi address again', function () {
    Notification::fake();
    storefrontCatalogue();
    [, , $domain] = clientAreaDomain($this->registry, 'oma-nimi.fi');
    $holder = $domain->contacts()->sole();
    $holder->update(['registry_data' => ['fi_identity' => '131052-308T'], 'email_verified_at' => now()]);

    $this->actingAs(User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewDomain::class, ['record' => $domain->getRouteKey()])
        ->callAction('correctHolder', [
            ...$holder->only(HolderDetails::STAFF_CORRECTABLE),
            'last_name' => 'Uusinimi',
            'email' => 'uusi@example.org',
            'postal_code' => '00100',
            'reason' => 'The holder asked by email on 2026-09-30 and confirmed it by phone.',
        ])
        ->assertHasNoActionErrors();

    $holder->refresh();
    $audit = AuditLog::query()->where('event', 'contact.corrected')->sole();

    expect($holder->last_name)->toBe('Uusinimi')
        ->and($holder->email)->toBe('uusi@example.org')
        ->and($holder->email_verified_at)->toBeNull()
        ->and(RegistryOperation::query()->where('type', 'set_contacts')->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($audit->context['by_staff'] ?? null)->toBeTrue()
        ->and($audit->context['fields'] ?? [])->toContain('last_name', 'email');

    Notification::assertSentOnDemand(VerifyHolderEmail::class, fn (VerifyHolderEmail $notice, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'uusi@example.org');

    // Read-only staff see the domain but can't change its holder.
    $this->actingAs(User::factory()->staff(StaffRole::ReadOnly)->withAppAuthentication()->create());
    Livewire::test(ViewDomain::class, ['record' => $domain->getRouteKey()])->assertActionHidden('correctHolder');
});

it('checks that a .fi or .ax holder’s email works, unless it is the customer’s own verified address', function () {
    Notification::fake();
    storefrontCatalogue();
    $customer = User::factory()->create(['email' => 'maija@example.org']);
    $account = Account::factory()->create();
    $own = Contact::factory()->for($account)->create(['email' => 'Maija@example.org']);
    $office = Contact::factory()->for($account)->create(['email' => 'toimisto@example.org']);
    $emails = app(HolderEmails::class);

    foreach ([$own, $office] as $contact) {
        $order = Order::factory()->for($account)->create(['user_id' => $customer->id, 'contact_id' => $contact->id]);
        OrderItem::factory()->for($order)->for(Tld::query()->where('name', 'fi')->sole())->create(['domain_name' => 'oma-'.$contact->id.'.fi']);
        $emails->checkForOrder($order, $customer);
    }

    expect($own->refresh()->email_verified_at)->not->toBeNull()
        ->and($office->refresh()->email_verified_at)->toBeNull();
    Notification::assertSentOnDemandTimes(VerifyHolderEmail::class, 1);

    $link = $emails->link($office);
    $this->get($link)->assertOk()->assertSee('toimisto@example.org');
    expect($office->refresh()->email_verified_at)->toBeNull();

    $this->post($link)->assertOk();
    expect($office->refresh()->email_verified_at)->not->toBeNull();

    // A link for an address that has changed since does nothing.
    $office->update(['email' => 'uusi@example.org', 'email_verified_at' => null]);
    $this->get($link)->assertForbidden();
});

it('publishes every ending’s prices, with renewal and restore fees, and how reminders are sent', function () {
    storefrontCatalogue();
    $com = Tld::query()->where('name', 'com')->sole();
    $com->update(['redemption_period_days' => 30]);
    TldCost::factory()->for($com)->create(['action' => PriceAction::Restore, 'years' => 1, 'cost_cents' => 8000]);

    // Each leads to the page about it (P70).
    $row = fn (string $locale, string $ending): string => '<th scope="row"><a href="'.url("/{$locale}/domains/{$ending}").'">.'.$ending.'</a></th>';

    $this->get('/en/prices')->assertOk()
        ->assertSee($row('en', 'fi'), false)
        ->assertSee($row('en', 'com'), false)
        ->assertSee('Renewal reminders');

    $this->get('/fi/prices?q=co')->assertOk()
        ->assertSee($row('fi', 'com'), false)
        ->assertDontSee($row('fi', 'fi'), false);

    $this->get('/sv/domain-rules')->assertOk()
        ->assertSee('https://www.prh.fi/', false)
        ->assertSee('https://www.euipo.europa.eu/', false);
});

it('takes requests for registration data through the report form, to answer well inside 72 hours', function () {
    Notification::fake();

    // abuseForm() is the report form's fields (tests/Feature/Abuse/AbuseReportsTest.php).
    $this->post('/en/abuse', abuseForm([
        'category' => 'data_request',
        'domain' => 'oma-nimi.com',
        'evidence' => 'We need the holder of oma-nimi.com for a civil claim: contract 2026-17.',
        'email' => 'lawyer@example.org',
    ]))->assertRedirect('/en/abuse');

    $report = AbuseReport::query()->sole();

    expect($report->category)->toBe(AbuseCategory::DataRequest)
        ->and($report->respond_by->toDateTimeString())->toBe(now()->addHours(48)->toDateTimeString());
});
