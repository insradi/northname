<?php

use App\ClientArea\ClientAreaProblem;
use App\Enums\AccountRole;
use App\Enums\DelayedChangeKind;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Enums\StaffRole;
use App\Filament\Resources\HolderChanges\Pages\ListHolderChanges;
use App\Filament\Resources\RegistryOperations\Pages\ViewRegistryOperation;
use App\Livewire\ClientArea\NewHolder;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\HolderChange;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Node\Sleeper;
use App\Notifications\HolderChangeNews;
use App\Notifications\SecurityAlert;
use App\Notifications\VerifyHolderEmail;
use App\Portfolio\DomainMoves;
use App\Portfolio\HolderChanges;
use App\Privacy\Retention;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Security\SecurityLinks;
use App\Support\Localization\Locales;
use Filament\Facades\Filament;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\RecordingSleeper;

/*
 * P66: giving a domain to another holder. The registry decides; for .fi the present holder does, with a key that Traficom
 * emails to them and nobody else.
 */

beforeEach(function () {
    Locales::apply('en');
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

/**
 * A domain of an account, its present holder and the one it is to get.
 *
 * @return array{0: User, 1: Account, 2: Domain, 3: Contact, 4: Contact}
 */
function holderStory(string $name = 'oma-nimi.fi'): array
{
    [$owner, $account, $domain] = clientAreaDomain(test()->registry, $name);
    $present = $domain->contacts()->sole();
    $present->update(['email' => 'nykyinen@example.org', 'first_name' => 'Nina', 'last_name' => 'Nykyinen']);
    $next = Contact::factory()->for($account)->create(['email' => 'uusi@example.org', 'first_name' => 'Uuno', 'last_name' => 'Uusi']);

    return [$owner, $account, $domain, $present, $next];
}

function askFor(Domain $domain, User $by, Contact $holder): HolderChange
{
    return app(HolderChanges::class)->ask($domain, $by, $holder, 'password', null)->refresh();
}

/**
 * The link in the email to the present holder.
 */
function keyLink(): string
{
    $sent = Notification::sent(new AnonymousNotifiable, HolderChangeNews::class)->firstWhere('kind', HolderChangeNews::KEY_FOR_YOU);

    return (string) $sent?->link;
}

it('gives a domain to another holder once the registry has made the change', function () {
    [$owner, $account, $domain, $present, $next] = holderStory('oma-nimi.com');
    $operator = Contact::factory()->for($account)->create();
    $domain->contacts()->attach($operator->id, ['role' => DomainContactRole::Tech->value]);

    $change = askFor($domain, $owner, $next);

    expect($change->status)->toBe(HolderChangeStatus::Done)
        ->and($this->registry->holderOf('oma-nimi.com'))->toBe('Uuno Uusi')
        // In every role: nobody is left behind who might answer for the domain.
        ->and($domain->contacts()->pluck('contacts.id')->unique()->all())->toBe([$next->id])
        ->and(HolderChanges::present($domain)?->id)->toBe($next->id)
        ->and($present->refresh()->first_name)->toBe('Nina')
        ->and(AuditLog::query()->where('event', 'domain.holder_changed')->sole()->account_id)->toBe($account->id);

    Notification::assertSentTo($owner, SecurityAlert::class, fn (SecurityAlert $alert): bool => str_contains((string) $alert->toMail($owner)->subject, 'holder details of oma-nimi.com were changed'));
    $this->actingAs($owner)->get(route('account.domains.holder', $domain))->assertOk()->assertSee('Uuno Uusi');
});

it('asks for it on the domain’s page, with the password and by the registry’s rules', function () {
    [$owner, $account, $domain] = holderStory();

    $this->actingAs($owner)->get(route('account.domains.show', $domain))->assertSee(route('account.domains.holder', $domain), false);
    $this->get(route('account.domains.holder', $domain))->assertOk()
        ->assertSee('Nina Nykyinen')
        ->assertSee('Traficom emails a key to the present holder');

    $page = Livewire::actingAs($owner)->test(NewHolder::class, ['domain' => $domain])
        ->assertSet('contactChoice', 'new')
        ->set('contact', array_merge(array_fill_keys(['last_name', 'organization', 'registration_number', 'address_line2', 'state', 'fi_birth_date'], null), [
            'type' => 'person', 'first_name' => 'Uuno', 'last_name' => 'Uusi', 'email' => 'uusi2@example.org', 'phone' => '+358 40 123 4567', 'address_line1' => 'Katu 1',
            'postal_code' => '00100', 'city' => 'Helsinki', 'country_code' => 'FI', 'fi_identity' => 'xyz', 'fi_holder_type' => '1',
        ]))
        ->set('password', 'password')
        ->call('ask')
        ->assertSet('problem', 'Please check the holder’s details.')
        ->assertHasErrors('contact.fi_identity');
    expect($account->contacts()->where('email', 'uusi2@example.org')->exists())->toBeFalse();

    $page->set('contact.fi_identity', '131052-308T')->set('password', 'wrong')->call('ask');
    expect($page->get('problem'))->not->toBeNull()
        ->and($page->get('password'))->toBe('')
        ->and(HolderChange::query()->count())->toBe(0);

    $page->set('password', 'password')->call('ask')->assertRedirect(route('account.domains.holder', $domain));
    expect(HolderChange::query()->sole()->status)->toBe(HolderChangeStatus::Done)
        // One try with a wrong password and one with the right one made one holder, not two.
        ->and($account->contacts()->where('email', 'uusi2@example.org')->count())->toBe(1);
});

it('waits for the key that Traficom emails to the present holder, who can enter it themselves', function () {
    [$owner, , $domain, $present, $next] = holderStory();
    $this->registry->needsHolderKey('oma-nimi.fi', 'Avain-9');

    $change = askFor($domain, $owner, $next);

    expect($change->status)->toBe(HolderChangeStatus::NeedsKey)
        ->and($change->key_sent_at)->not->toBeNull()
        ->and(HolderChanges::present($domain)?->id)->toBe($present->id);

    Notification::assertSentTo($owner, HolderChangeNews::class, fn (HolderChangeNews $news): bool => $news->kind === HolderChangeNews::KEY_SENT
        && str_contains(implode("\n", $news->toMail($owner)->introLines), 'It makes Uuno Uusi the holder only with that key.'));
    Notification::assertSentOnDemand(HolderChangeNews::class, function (HolderChangeNews $news, array $channels, AnonymousNotifiable $to): bool {
        $mail = $news->toMail($to);

        return $to->routes['mail'] === 'nykyinen@example.org' && $mail->subject === 'May Uuno Uusi become the holder of oma-nimi.fi?' && $mail->actionUrl === keyLink();
    });

    auth()->logout();
    $link = keyLink();
    $this->get($link)->assertOk()->assertSee('New holder: Uuno Uusi')->assertSee('without the key you stay the holder');
    expect($change->refresh()->status)->toBe(HolderChangeStatus::NeedsKey);

    $this->post($link, ['change' => $change->uuid, 'key' => 'with space'])->assertStatus(422)->assertSee('Paste the key exactly');
    $this->post($link, ['change' => $change->uuid, 'key' => 'Vaara'])->assertOk()->assertSee('The registry didn’t accept that key.')->assertDontSee('Thank you');
    expect($change->refresh()->status)->toBe(HolderChangeStatus::NeedsKey)
        ->and($change->holder_key)->toBeNull();

    $this->post($link, ['change' => $change->uuid, 'key' => ' Avain-9 '])->assertOk()->assertSee('oma-nimi.fi has its new holder.')->assertDontSee('Key for oma-nimi.fi');
    $change->refresh();

    expect($change->status)->toBe(HolderChangeStatus::Done)
        ->and($change->holder_key)->toBeNull()
        ->and(HolderChanges::present($domain)?->id)->toBe($next->id)
        ->and($this->registry->holderOf('oma-nimi.fi'))->toBe('Uuno Uusi')
        // The key is nowhere staff or a backup reader could find it.
        ->and((string) RegistryOperation::query()->get()->toJson())->not->toContain('Avain-9')->not->toContain('Vaara')
        ->and((string) AuditLog::query()->get()->toJson())->not->toContain('Avain-9')->not->toContain('Vaara');

    // A .fi holder's email must be shown to work.
    Notification::assertSentOnDemand(VerifyHolderEmail::class, fn (VerifyHolderEmail $notice, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'uusi@example.org');
    $this->get($link)->assertOk()->assertSee('Nothing waits for a key from you.');
});

it('keeps the key encrypted while it is on its way, and takes one from an owner too', function () {
    [$owner, , $domain, , $next] = holderStory();
    $this->registry->needsHolderKey('oma-nimi.fi', 'Avain-9');
    $change = askFor($domain, $owner, $next);

    $this->actingAs($owner)->get(route('account.domains.holder', $domain))->assertOk()->assertSee('Needs a key')->assertSee('Send the key');
    $this->get(route('account.domains.show', $domain))->assertSee('Needs a key');

    $this->post(route('account.domains.holder.key', $domain), ['key' => 'Vaara'])->assertSessionHasErrorsIn('holder', ['key' => 'The registry didn’t accept that key.']);

    // The registry doesn't answer right away: the page waits a little, the key stays with the change, and nothing readable is
    // stored.
    $sleeper = new RecordingSleeper;
    app()->instance(Sleeper::class, $sleeper);
    $this->registry->failNext('changeHolder', RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'No answer.'));
    $this->post(route('account.domains.holder.key', $domain), ['key' => 'Avain-9'])
        ->assertRedirect(route('account.domains.holder', $domain))
        ->assertSessionHas('status', 'The key is on its way to the registry. This page shows what it says.');
    expect(array_sum($sleeper->slept))->toBe(10000);

    expect($change->refresh()->status)->toBe(HolderChangeStatus::Asked)
        ->and($change->holder_key)->toBe('Avain-9')
        ->and((string) DB::table('holder_changes')->value('holder_key'))->not->toContain('Avain-9')
        ->and($change->toArray())->not->toHaveKey('holder_key');

    $this->post(route('account.domains.holder.key', $domain), ['key' => 'Avain-9'])->assertSessionHasErrorsIn('holder', ['key' => 'This change isn’t waiting for a key.']);

    // The retry's own job, which the test queue has no use for, comes after a minute; the sweeper after five.
    $this->travel(7)->minutes();
    $this->artisan('registry:sweep')->assertSuccessful();
    expect($change->refresh()->status)->toBe(HolderChangeStatus::Done);

    // With an answer in time, the page has it.
    [$owner, , $other, , $next] = holderStory('toinen.fi');
    $this->registry->needsHolderKey('toinen.fi', 'Avain-8');
    askFor($other, $owner, $next);
    $this->actingAs($owner)->post(route('account.domains.holder.key', $other), ['key' => 'Avain-8'])->assertSessionHas('status', 'The registry has made the change.');
});

it('lets only the link from the email open the present holder’s page', function () {
    [$owner, , $domain, $present, $next] = holderStory();
    $this->registry->needsHolderKey('oma-nimi.fi', 'Avain-9');
    $change = askFor($domain, $owner, $next);
    $link = keyLink();

    $this->get(route('holder-key.show', ['holderChange' => $change->uuid]))->assertForbidden();
    $this->get(str_replace('holder=', 'holder=0', $link))->assertForbidden();

    // Whoever the domain has gone to meanwhile, or whose address was corrected since, isn't who the email was for.
    $present->update(['email' => 'korjattu@example.org']);
    $this->get($link)->assertOk()->assertSee('Nothing waits for a key from you.')->assertDontSee('Uuno');
    $this->travel(31)->days();
    $this->get($link)->assertForbidden();
});

it('has another key sent, is cancelled, or ends by itself when nobody passes the key on', function () {
    [$owner, , $domain, $present, $next] = holderStory();
    $this->registry->needsHolderKey('oma-nimi.fi', 'Avain-9');
    $change = askFor($domain, $owner, $next);

    $this->travel(20)->days();
    $this->actingAs($owner)->post(route('account.domains.holder.again', $domain))->assertSessionHasNoErrors();
    expect($change->refresh()->status)->toBe(HolderChangeStatus::NeedsKey)
        ->and($change->key_sent_at?->isSameDay(now()))->toBeTrue()
        ->and($this->registry->callCount('changeHolder'))->toBe(2);

    $this->post(route('account.domains.holder.cancel', $domain))->assertSessionHasNoErrors();
    expect($change->refresh()->status)->toBe(HolderChangeStatus::Cancelled);
    $this->get(route('account.domains.holder', $domain))->assertSee('Cancelled: the holder is the same as before.')->assertSee('Change the holder');

    $change = askFor($domain, $owner, $next);
    $this->travel(29)->days();
    $this->artisan('portfolio:close')->assertSuccessful();
    expect($change->refresh()->status)->toBe(HolderChangeStatus::NeedsKey);

    $this->travel(2)->days();
    $this->artisan('portfolio:close')->assertSuccessful();
    expect($change->refresh()->status)->toBe(HolderChangeStatus::Cancelled)
        ->and($change->problem)->toBe(HolderChanges::KEY_RAN_OUT)
        ->and(HolderChanges::present($domain)?->id)->toBe($present->id);
    Notification::assertSentTo($owner, HolderChangeNews::class, fn (HolderChangeNews $news): bool => $news->kind === HolderChangeNews::ENDED
        && str_contains(implode("\n", $news->toMail($owner)->introLines), 'Nobody passed on the key while it worked'));
});

it('asks the present holder once for all the .fi domains of a move', function () {
    [$owner, $account, $domain, $present] = holderStory();
    $second = Domain::factory()->for($account)->create(['tld_id' => $domain->tld_id, 'name' => 'toinen.fi', 'unicode_name' => 'toinen.fi']);
    $second->contacts()->attach($present->id, ['role' => DomainContactRole::Registrant->value]);
    $this->registry->withDomain('toinen.fi')->needsHolderKey('oma-nimi.fi', 'Avain-1')->needsHolderKey('toinen.fi', 'Avain-2');

    $taker = User::factory()->create(['email' => 'saaja@example.org']);
    $to = Account::factory()->create();
    $to->users()->attach($taker->id, ['role' => AccountRole::Owner->value]);
    $next = Contact::factory()->for($to)->create(['first_name' => 'Uuno', 'last_name' => 'Uusi']);
    $moves = app(DomainMoves::class);
    $move = $moves->start($account, $owner, [$domain, $second], 'saaja@example.org', true, 'password', null)->refresh();
    $moves->accept($move, $taker, $to, $next, ['our_terms', 'traficom_fi']);

    expect(HolderChange::query()->where('status', HolderChangeStatus::NeedsKey->value)->count())->toBe(2)
        ->and(Notification::sent(new AnonymousNotifiable, HolderChangeNews::class)->count())->toBe(1);
    Notification::assertSentToTimes($taker, HolderChangeNews::class, 1);

    $link = keyLink();
    $this->get($link)->assertOk()->assertSee('Key for oma-nimi.fi')->assertSee('Key for toinen.fi');
    $this->post($link, ['change' => HolderChange::query()->where('domain_id', $second->id)->sole()->uuid, 'key' => 'Avain-2'])->assertOk()
        ->assertSee('toinen.fi has its new holder.')
        ->assertSee('Key for oma-nimi.fi')
        ->assertDontSee('Key for toinen.fi');

    expect($this->registry->holderOf('toinen.fi'))->toBe('Uuno Uusi')
        ->and($this->registry->holderOf('oma-nimi.fi'))->toBeNull()
        ->and(DomainMove::query()->sole()->new_holder)->toBeTrue();
});

it('waits for the owners where they want that', function () {
    [$owner, $account, $domain, $present, $next] = holderStory('oma-nimi.com');
    $account->update(['change_delay' => true]);

    $change = askFor($domain, $owner, $next);
    $held = DelayedChange::query()->sole();

    expect($change->status)->toBe(HolderChangeStatus::Held)
        ->and($held->kind)->toBe(DelayedChangeKind::Holder)
        ->and($this->registry->callCount('changeHolder'))->toBe(0);
    $this->actingAs($owner)->get(route('account.domains.holder', $domain))->assertOk()->assertSee('Make Uuno Uusi the holder of oma-nimi.com');

    $this->post(SecurityLinks::delayedChange($held, 'cancel', $owner))->assertOk();
    expect($change->refresh()->status)->toBe(HolderChangeStatus::Cancelled)
        ->and(HolderChanges::present($domain)?->id)->toBe($present->id);

    $change = askFor($domain, $owner, $next);
    $this->travel(25)->hours();
    $this->artisan('security:apply-delayed-changes')->assertSuccessful();
    expect($change->refresh()->status)->toBe(HolderChangeStatus::Done);
});

it('refuses when it isn’t an owner who asks, or the domain can’t change hands now', function () {
    [$owner, $account, $domain, $present, $next] = holderStory('oma-nimi.com');
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);

    expect(fn () => askFor($domain, $technical, $next))->toThrow(ClientAreaProblem::class, 'Only the account’s owners can do this.')
        ->and(fn () => askFor($domain, $owner, $present))->toThrow(ClientAreaProblem::class, 'That is the holder oma-nimi.com has.')
        ->and(fn () => askFor($domain, $owner, Contact::factory()->create()))->toThrow(ClientAreaProblem::class, 'Choose one of your own contacts');
    $this->actingAs($technical)->get(route('account.domains.holder', $domain))->assertOk()->assertSee('Only the account’s owners can do this.')->assertDontSee('Change the holder');
    Livewire::actingAs($technical)->test(NewHolder::class, ['domain' => $domain])->call('ask')->assertSet('problem', 'Only the account’s owners can do this.');

    $stranger = User::factory()->create();
    Account::factory()->create()->users()->attach($stranger->id, ['role' => AccountRole::Owner->value]);
    $this->actingAs($stranger)->get(route('account.domains.holder', $domain))->assertNotFound();
    Livewire::actingAs($stranger)->test(NewHolder::class, ['domain' => $domain])->assertNotFound();

    $domain->update(['suspended_at' => now()]);
    expect(fn () => askFor($domain, $owner, $next))->toThrow(ClientAreaProblem::class, 'is suspended because of a report of abuse');
    $domain->update(['suspended_at' => null, 'status' => DomainStatus::Expired]);
    expect(fn () => askFor($domain, $owner, $next))->toThrow(ClientAreaProblem::class, 'can’t be changed while it is not active');
    $domain->update(['status' => DomainStatus::Active]);
    $account->update(['frozen_at' => now()]);
    expect(fn () => askFor($domain->refresh(), $owner, $next))->toThrow(ClientAreaProblem::class, 'This account is frozen')
        ->and(HolderChange::query()->count())->toBe(0);
});

it('asks only so often in a day, because each time the present holder may get an email', function () {
    [$owner, , $domain, , $next] = holderStory();
    config()->set('northname.portfolio.holder_changes_a_day', 2);
    $this->registry->needsHolderKey('oma-nimi.fi', 'Avain-9');

    foreach ([1, 2] as $time) {
        app(HolderChanges::class)->cancel(askFor($domain, $owner, $next), $owner);
    }

    expect(fn () => askFor($domain, $owner, $next))->toThrow(ClientAreaProblem::class, 'That is as much as we do in a day.');
    $this->travel(25)->hours();
    expect(askFor($domain, $owner, $next)->status)->toBe(HolderChangeStatus::NeedsKey);
});

it('says so when the registry refuses, and the holder stays', function () {
    [$owner, , $domain, $present, $next] = holderStory('oma-nimi.com');
    $this->registry->failNext('changeHolder', RegistryError::permanent(RegistryError::INVALID_REQUEST, 'No.'));

    expect(askFor($domain, $owner, $next)->status)->toBe(HolderChangeStatus::Failed)
        ->and(HolderChanges::present($domain)?->id)->toBe($present->id);
    Notification::assertSentTo($owner, HolderChangeNews::class, fn (HolderChangeNews $news): bool => $news->kind === HolderChangeNews::ENDED);
    $this->actingAs($owner)->get(route('account.domains.holder', $domain))->assertSee('The registry did not make the change')->assertSee('Change the holder');
});

it('is reported as done by staff where a person has to make it in the registry’s panel', function () {
    [$owner, , $domain, , $next] = holderStory('oma-nimi.com');
    $this->registry->failNext('changeHolder', RegistryError::needsHuman(RegistryError::INVALID_REQUEST, 'Change the owner by hand.'));
    $change = askFor($domain, $owner, $next);
    $operation = RegistryOperation::query()->where('type', RegistryOperationType::ChangeHolder->value)->sole();

    expect($change->status)->toBe(HolderChangeStatus::Asked)
        ->and($operation->status)->toBe(RegistryOperationStatus::NeedsHuman);
    $this->actingAs($owner)->get(route('account.domains.holder', $domain))->assertSee('This registry’s changes of holder are made by hand.');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create());
    Livewire::test(ListHolderChanges::class)->assertCanSeeTableRecords([$change])->assertSee('uusi@example.org')->assertTableActionVisible('showHolderOperation', $change);
    Livewire::test(ViewRegistryOperation::class, ['record' => $operation->getRouteKey()])->assertActionVisible('doneByHand')->callAction('doneByHand')->assertHasNoActionErrors()->assertActionHidden('doneByHand');

    expect($change->refresh()->status)->toBe(HolderChangeStatus::Done)
        ->and($operation->refresh()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and(HolderChanges::present($domain)?->id)->toBe($next->id)
        ->and(AuditLog::query()->where('event', 'registry_operation.done_by_hand')->sole()->getAttribute('actor_role'))->toBe('support');

    // Only for what nothing at the registry could show.
    $other = RegistryOperation::factory()->for($domain)->create(['type' => RegistryOperationType::SetLock, 'status' => RegistryOperationStatus::NeedsHuman]);
    Livewire::test(ViewRegistryOperation::class, ['record' => $other->getRouteKey()])->assertActionHidden('doneByHand');
});

it('keeps the details of a holder to be, however old they are', function () {
    [$owner, , $domain, , $next] = holderStory();
    $next->update(['registry_data' => ['fi_identity' => '131052-308T']]);
    Contact::query()->whereKey($next->id)->update(['updated_at' => now()->subYears(2)]);
    $this->registry->needsHolderKey('oma-nimi.fi', 'Avain-9');
    $change = askFor($domain, $owner, $next);

    app(Retention::class)->apply();

    expect($next->refresh()->first_name)->toBe('Uuno')
        ->and($next->getAttribute('registry_data'))->toBe(['fi_identity' => '131052-308T'])
        ->and($change->refresh()->status)->toBe(HolderChangeStatus::NeedsKey);
});
