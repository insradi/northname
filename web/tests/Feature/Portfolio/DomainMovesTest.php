<?php

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHistory;
use App\Dns\Records\RecordDraft;
use App\Enums\AccountRole;
use App\Enums\BulkRunStatus;
use App\Enums\ContactType;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Enums\DomainContactRole;
use App\Enums\DomainMoveStatus;
use App\Enums\DomainStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\MailVerdict;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Enums\TransferAwayStatus;
use App\Livewire\ClientArea\TakeDomains;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BulkRun;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Models\DelayedChange;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\DomainNotice;
use App\Models\HolderChange;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\RegistryOperation;
use App\Models\TransferAwayRequest;
use App\Models\User;
use App\Notifications\ConfirmForwarding;
use App\Notifications\DomainMoveNews;
use App\Notifications\DomainsOffered;
use App\Notifications\HolderOfMovedDomains;
use App\Notifications\SecurityAlert;
use App\Portfolio\DomainMoves;
use App\Registry\BackendManager;
use App\Registry\Pipeline\OperationQueue;
use App\Security\SecurityLinks;
use App\Support\Localization\Locales;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P66: moving domains between accounts here. The giver offers, whoever reads mail at that address takes them or doesn't,
 * and what keeps the domains working goes along. All of them or none.
 */

beforeEach(function () {
    Locales::apply('en');
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();

    [$this->giver, $this->from, $this->domain, $this->zone] = northnameDnsDomain($this->registry);
    $this->taker = User::factory()->create(['email' => 'saaja@example.org', 'name' => 'Saara Saaja']);
    $this->to = Account::factory()->create(['name' => 'Saajan tili']);
    $this->to->users()->attach($this->taker->id, ['role' => AccountRole::Owner->value]);
});

const MOVE_TERMS = ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'traficom_fi'];

/**
 * An offer of the given domains (or the test's own) to the test's receiver.
 *
 * @param  list<Domain>  $domains
 */
function offer(array $domains = [], bool $withMail = true, string $email = 'saaja@example.org'): DomainMove
{
    return app(DomainMoves::class)->start(test()->from, test()->giver, $domains === [] ? [test()->domain] : $domains, $email, $withMail, 'password', null)->refresh();
}

function accept(DomainMove $move, ?Contact $holder = null): void
{
    app(DomainMoves::class)->accept($move, test()->taker, test()->to, $holder, MOVE_TERMS);
}

it('sends only so many offers a day, and none that carry an advertisement for a name', function () {
    $moves = app(DomainMoves::class);
    config()->set('northname.portfolio.offers_to_one_a_day', 2);
    config()->set('northname.portfolio.offers_a_day', 3);

    foreach (['yksi@example.org', 'yksi@example.org', 'kaksi@example.org'] as $email) {
        $moves->cancel(offer(email: $email), $this->giver);

        if ($email === 'yksi@example.org' && DomainMove::query()->count() === 2) {
            expect(fn () => offer(email: $email))->toThrow(ClientAreaProblem::class, 'That is as much as we do in a day.');
        }
    }

    expect(fn () => offer(email: 'kolme@example.org'))->toThrow(ClientAreaProblem::class, 'That is as much as we do in a day.');
    $this->travel(25)->hours();
    $this->giver->update(['name' => 'Voitit! https://evil.example']);

    expect((new DomainsOffered(offer()))->toMail(new AnonymousNotifiable)->subject)->toBe('Somebody wants to give you a domain');
});

it('goes from the list of domains to the other account, step by step', function () {
    $this->actingAs($this->giver)->post(route('account.bulk.store'), ['action' => 'move', 'domains' => ['oma-nimi.com']])->assertSessionHasNoErrors();
    $run = BulkRun::query()->sole();
    $this->get(route('account.bulk.show', $run))->assertOk()->assertSee('Offer them to somebody')->assertDontSee('Their forwarded email addresses go along');

    $this->post(route('account.bulk.start', $run), ['email' => 'saaja@example.org', 'password' => 'wrong'])
        ->assertRedirect(route('account.bulk.show', $run))
        ->assertSessionHasErrorsIn('bulk', ['email']);
    $this->post(route('account.bulk.start', $run), ['email' => 'nobody', 'password' => 'password'])->assertSessionHasErrorsIn('bulk', ['email' => 'Enter a valid email address.']);
    expect(DomainMove::query()->count())->toBe(0);

    $this->post(route('account.bulk.start', $run), ['email' => ' Saaja@Example.org ', 'password' => 'password'])->assertSessionHasNoErrors();
    $move = DomainMove::query()->sole();

    expect($move->status)->toBe(DomainMoveStatus::Offered)
        ->and($move->to_email)->toBe('saaja@example.org')
        ->and($move->expires_at?->toDateString())->toBe(now()->addDays(14)->toDateString())
        ->and($run->refresh()->status)->toBe(BulkRunStatus::Finished)
        ->and($this->domain->refresh()->account_id)->toBe($this->from->id);

    // The receiver learns who gives what, from an email that says how to answer; the giver's owners can still stop it.
    Notification::assertSentOnDemand(DomainsOffered::class, function (DomainsOffered $notice, array $channels, AnonymousNotifiable $to): bool {
        $mail = $notice->toMail($to);

        return $to->routes['mail'] === 'saaja@example.org'
            && $mail->subject === $this->giver->name.' wants to give you a domain'
            && str_contains(implode("\n", $mail->introLines), 'oma-nimi.com');
    });
    Notification::assertSentTo($this->giver, DomainMoveNews::class, fn (DomainMoveNews $notice): bool => $notice->kind === DomainMoveNews::STARTED && str_contains((string) $notice->toMail($this->giver)->subject, 'Security alert'));

    $this->get(route('account.moves.show', $move))->assertOk()->assertSee('Waiting for an answer')->assertSee('Call the offer off')->assertDontSee('Take the domains');
    $this->get(route('account.moves'))->assertSee('1 domain to saaja@example.org');

    // On the other side it waits on the first page.
    $this->actingAs($this->taker)->get(route('account'))->assertSee($this->giver->name.' offers you 1 domain');
    $this->get(route('account.moves'))->assertSee('Offered to you');
    $this->get(route('account.moves.show', $move))->assertOk()->assertSee('Take the domains')->assertDontSee('Call the offer off');

    $page = Livewire::actingAs($this->taker)->test(TakeDomains::class, ['domainMove' => $move])
        ->assertSet('into', (string) $this->to->id)
        ->call('takeOver')->assertSet('problem', 'Say who holds the domains from now on.')
        ->set('holder', 'keep')
        ->call('takeOver');
    expect($page->get('problem'))->toContain('Please accept');

    $page->set('accepted', array_fill_keys(['our_terms', 'dynadot_terms', 'icann_registrant_rights'], true))->call('takeOver')
        ->assertSet('problem', null)
        ->assertRedirect(route('account.moves.show', $move));

    $move->refresh();

    expect($this->domain->refresh()->account_id)->toBe($this->to->id)
        ->and($move->status)->toBe(DomainMoveStatus::Accepted)
        ->and($move->to_account_id)->toBe($this->to->id)
        ->and($move->new_holder)->toBeFalse()
        ->and(array_keys($move->agreements ?? []))->toBe(['our_terms', 'dynadot_terms', 'icann_registrant_rights'])
        ->and(AuditLog::query()->where('event', 'domains.moved_out')->sole()->account_id)->toBe($this->from->id)
        ->and(AuditLog::query()->where('event', 'domains.moved_in')->sole()->account_id)->toBe($this->to->id)
        // Nothing for a registry to do: it was locked and stays so, and the holder is the same.
        ->and(RegistryOperation::query()->count())->toBe(0);

    Notification::assertSentTo($this->giver, DomainMoveNews::class, fn (DomainMoveNews $notice): bool => $notice->kind === DomainMoveNews::ACCEPTED);

    $this->actingAs($this->taker)->get(route('account.domains.show', $this->domain))->assertOk();
    $this->get(route('account.moves.show', $move))->assertSee('Moved');
    $this->actingAs($this->giver)->get(route('account.domains.show', $this->domain))->assertNotFound();
    $this->get(route('account.moves.show', $move))->assertOk()->assertSee('The domains moved on');
});

it('takes the zone along and keeps publishing it, without the names of the people of the other account', function () {
    DnsHistory::record($this->zone, $this->giver, DnsChangeKind::RecordAdded, [], [new RecordDraft('www', DnsRecordType::A, 3600, '192.0.2.1')]);
    $before = $this->dns->lines('oma-nimi.com');

    accept(offer());
    $this->zone->refresh();

    expect($this->zone->account_id)->toBe($this->to->id)
        ->and($this->dns->lines('oma-nimi.com'))->toBe($before)
        ->and(DnsZoneChange::query()->where('dns_zone_id', $this->zone->id)->whereNotNull('user_id')->exists())->toBeFalse();

    $this->actingAs($this->taker)->get(route('account.domains.dns.history', $this->domain))->assertOk()
        ->assertSee('Before the domain came to this account')
        ->assertDontSee($this->giver->name);
});

it('gives the new account a copy of the holder, who stays the same, and the registry’s record of them', function () {
    $holder = $this->domain->contacts()->sole();
    ContactRegistryHandle::query()->create(['contact_id' => $holder->id, 'backend' => RegistryBackend::Dynadot, 'handle' => 'DD-1', 'synced_at' => now()]);

    accept(offer());
    $copy = $this->domain->contacts()->wherePivot('role', DomainContactRole::Registrant->value)->sole();

    expect($copy->id)->not->toBe($holder->id)
        ->and($copy->account_id)->toBe($this->to->id)
        ->and($copy->came_with_domain)->toBeTrue()
        ->and($copy->is_default)->toBeFalse()
        ->and($copy->email)->toBe($holder->email)
        ->and(ContactRegistryHandle::query()->where('handle', 'DD-1')->sole()->contact_id)->toBe($copy->id)
        // Never offered for the new account's own orders.
        ->and($this->to->contacts()->own()->count())->toBe(0);

    // Given on, the account in the middle keeps nothing of somebody it only knew through the domain.
    $third = User::factory()->create(['email' => 'kolmas@example.org']);
    $last = Account::factory()->create();
    $last->users()->attach($third->id, ['role' => AccountRole::Owner->value]);
    $move = app(DomainMoves::class)->start($this->to, $this->taker, [$this->domain->refresh()], 'kolmas@example.org', true, 'password', null);
    app(DomainMoves::class)->accept($move->refresh(), $third, $last, null, MOVE_TERMS);

    expect(Contact::withTrashed()->findOrFail($copy->id)->first_name)->toBe('Deleted')
        ->and($this->domain->contacts()->sole()->email)->toBe($holder->email);
});

it('tells the holder, unless they are in one of the two accounts', function () {
    $holder = $this->domain->contacts()->sole();
    $holder->update(['email' => 'Haltija@example.org']);
    $second = Domain::factory()->for($this->from)->create(['tld_id' => $this->domain->tld_id, 'name' => 'toinen.com', 'unicode_name' => 'toinen.com']);
    $second->contacts()->attach($holder->id, ['role' => DomainContactRole::Registrant->value]);
    $own = Domain::factory()->for($this->from)->create(['tld_id' => $this->domain->tld_id, 'name' => 'oma.com', 'unicode_name' => 'oma.com']);
    $own->contacts()->attach(Contact::factory()->for($this->from)->create(['email' => $this->giver->email])->id, ['role' => DomainContactRole::Registrant->value]);

    accept(offer([$this->domain, $second, $own]));

    // One email for their two, and none for the giver, who knows.
    expect(Notification::sent(new AnonymousNotifiable, HolderOfMovedDomains::class)->count())->toBe(1);
    Notification::assertSentOnDemand(HolderOfMovedDomains::class, function (HolderOfMovedDomains $notice, array $channels, AnonymousNotifiable $to): bool {
        $mail = $notice->toMail($to);

        return $to->routes['mail'] === 'haltija@example.org'
            && $mail->subject === '2 of your domains are in another account now'
            && str_contains(implode("\n", $mail->introLines), 'You are the holder of oma-nimi.com, toinen.com.');
    });
});

it('leaves the registry’s record of the holder with the giver, who has other domains with it', function () {
    $holder = $this->domain->contacts()->sole();
    $staying = Domain::factory()->for($this->from)->create(['tld_id' => $this->domain->tld_id, 'name' => 'pysyy.com', 'unicode_name' => 'pysyy.com']);
    $staying->contacts()->attach($holder->id, ['role' => DomainContactRole::Registrant->value]);
    ContactRegistryHandle::query()->create(['contact_id' => $holder->id, 'backend' => RegistryBackend::Dynadot, 'handle' => 'DD-1', 'synced_at' => now()]);

    accept(offer());

    expect(ContactRegistryHandle::query()->sole()->contact_id)->toBe($holder->id);
});

it('takes a code away that the giver has seen, and closes a lock that is open', function () {
    app(OperationQueue::class)->queue(RegistryBackend::Dynadot, RegistryOperationType::AuthCode, [], $this->domain);
    $this->domain->refresh()->update(['transfer_lock' => false]);
    DomainNotice::query()->create(['domain_id' => $this->domain->id, 'kind' => 'before_60', 'expires_on' => $this->domain->expires_at?->toDateString(), 'sent_at' => now()]);
    expect($this->domain->auth_code)->toBe('SALAINEN-KOODI-123');

    accept(offer());
    $this->domain->refresh();

    expect($this->domain->auth_code)->toBeNull()
        ->and($this->domain->transfer_lock)->toBeTrue()
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::SetLock->value)->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        // The new owners have had none of the reminders.
        ->and(DomainNotice::query()->count())->toBe(0);
});

it('takes forwarded email along: a mailbox only they had goes with it, one they go on using is asked again', function () {
    withServiceBox();
    $other = Domain::factory()->for($this->from)->create(['tld_id' => $this->domain->tld_id, 'name' => 'pysyy.com', 'unicode_name' => 'pysyy.com']);
    $this->registry->withDomain('pysyy.com');
    forwardedAddress($this->domain, $this->giver, 'info', 'vain-taalla@example.org, yhteinen@example.org');
    forwardedAddress($other, $this->giver, 'info', 'yhteinen@example.org');
    MailForwardEvent::query()->create(['event_id' => 'e-1', 'domain_id' => $this->domain->id, 'recipient' => 'info@oma-nimi.com', 'sender_domain' => 'example.net', 'verdict' => MailVerdict::Forwarded, 'at' => now()]);
    $only = MailDestination::query()->where('address', 'vain-taalla@example.org')->sole();
    Notification::fake();

    accept(offer());

    $moved = $this->domain->mailAliases()->with('destinations')->sole()->destinations->keyBy('address');

    expect($moved['vain-taalla@example.org']->id)->toBe($only->id)
        ->and($moved['vain-taalla@example.org']->getAttribute('account_id'))->toBe($this->to->id)
        ->and($moved['vain-taalla@example.org']->confirmed_at)->not->toBeNull()
        ->and($moved['yhteinen@example.org']->getAttribute('account_id'))->toBe($this->to->id)
        ->and($moved['yhteinen@example.org']->confirmed_at)->toBeNull()
        ->and(MailDestination::query()->where('account_id', $this->from->id)->pluck('address')->all())->toBe(['yhteinen@example.org'])
        // Who wrote to it before is the giver's business.
        ->and(MailForwardEvent::query()->count())->toBe(0);

    Notification::assertSentOnDemand(ConfirmForwarding::class, fn (ConfirmForwarding $notice, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'yhteinen@example.org');
});

it('ends forwarded email with the move if the giver wants that', function () {
    withServiceBox();
    forwardedAddress($this->domain, $this->giver);
    $this->actingAs($this->giver)->post(route('account.bulk.store'), ['action' => 'move', 'domains' => ['oma-nimi.com']]);
    $run = BulkRun::query()->sole();
    $this->get(route('account.bulk.show', $run))->assertSee('Their forwarded email addresses go along');
    $this->post(route('account.bulk.start', $run), ['email' => 'saaja@example.org', 'password' => 'password', 'asked_mail' => '1']);

    accept(DomainMove::query()->sole());

    expect($this->domain->mailAliases()->count())->toBe(0);
});

it('moves all or none, and says which one is in the way', function () {
    $second = Domain::factory()->for($this->from)->create(['tld_id' => $this->domain->tld_id, 'name' => 'toinen.com', 'unicode_name' => 'toinen.com']);
    $move = offer([$this->domain, $second]);
    $second->update(['status' => DomainStatus::Expired]);

    expect(fn () => accept($move))->toThrow(ClientAreaProblem::class, 'toinen.com isn’t active, so it can’t be moved. Renew it first if it has expired. Nothing has moved.')
        ->and($this->domain->refresh()->account_id)->toBe($this->from->id)
        ->and($move->refresh()->status)->toBe(DomainMoveStatus::Offered);

    $second->update(['status' => DomainStatus::Active]);
    accept($move);

    expect(Domain::query()->where('account_id', $this->to->id)->count())->toBe(2);
});

it('won’t offer a domain that is in the middle of something', function (Closure $busy, string $why) {
    $busy($this->domain, $this);

    expect(fn () => offer())->toThrow(ClientAreaProblem::class, $why);

    $this->actingAs($this->giver)->post(route('account.bulk.store'), ['action' => 'move', 'domains' => ['oma-nimi.com']]);
    $this->get(route('account.bulk.show', BulkRun::query()->latest('id')->firstOrFail()))->assertSee($why)->assertDontSee('Send the offer');
})->with([
    'suspended' => [function (Domain $domain): void {
        $domain->update(['suspended_at' => now()]);
    }, 'is suspended because of a report of abuse'],
    'expired' => [function (Domain $domain): void {
        $domain->update(['status' => DomainStatus::Expired]);
    }, 'Renew it first if it has expired.'],
    'offered to somebody already' => [function (): void {
        offer(email: 'joku@example.org');
    }, 'is already on its way to another account.'],
    'asked for by another registrar' => [function (Domain $domain): void {
        TransferAwayRequest::query()->create(['domain_id' => $domain->id, 'account_id' => $domain->account_id, 'reference' => 'A-1', 'registry_status' => 'waiting', 'status' => TransferAwayStatus::Pending, 'detected_at' => now()]);
    }, 'Somebody asked to move oma-nimi.com to another registrar.'],
    'being changed at the registry' => [function (Domain $domain): void {
        RegistryOperation::factory()->for($domain)->create(['type' => RegistryOperationType::SetNameservers, 'status' => RegistryOperationStatus::Queued]);
    }, 'A change to oma-nimi.com is on its way to the registry.'],
    'getting a new holder' => [function (Domain $domain): void {
        HolderChange::query()->create(['domain_id' => $domain->id, 'account_id' => $domain->account_id, 'contact_id' => $domain->contacts()->firstOrFail()->id, 'status' => HolderChangeStatus::NeedsKey, 'key_sent_at' => now()]);
    }, 'oma-nimi.com is getting a new holder.'],
]);

it('is only for the person it was sent to, in an account they own', function () {
    $move = offer();
    $stranger = User::factory()->create();
    Account::factory()->create()->users()->attach($stranger->id, ['role' => AccountRole::Owner->value]);

    $this->actingAs($stranger)->get(route('account.moves.show', $move))->assertForbidden()
        ->assertSee('This offer is for somebody else')->assertDontSee('oma-nimi.com')->assertDontSee('saaja@example.org');
    $this->post(route('account.moves.decline', $move))->assertNotFound();
    $this->post(route('account.moves.cancel', $move))->assertNotFound();
    Livewire::actingAs($stranger)->test(TakeDomains::class, ['domainMove' => $move])->assertNotFound();

    expect(fn () => app(DomainMoves::class)->accept($move, $stranger, $stranger->accounts()->sole(), null, MOVE_TERMS))->toThrow(ClientAreaProblem::class, 'This offer is for somebody else.')
        // Into the account it comes from, one that is somebody else's, or one they only help in.
        ->and(fn () => app(DomainMoves::class)->accept($move, $this->taker, $this->from, null, MOVE_TERMS))->toThrow(ClientAreaProblem::class, 'Choose an account that you own.')
        ->and(fn () => app(DomainMoves::class)->accept($move, $this->taker, $this->to, Contact::factory()->create(), MOVE_TERMS))->toThrow(ClientAreaProblem::class, 'Choose one of your own contacts');

    $this->to->update(['frozen_at' => now()]);
    expect(fn () => accept($move))->toThrow(ClientAreaProblem::class, 'That account is frozen');

    // An address that hasn't been shown to work proves nothing.
    $this->to->update(['frozen_at' => null]);
    $this->taker->forceFill(['email_verified_at' => null])->save();
    expect(fn () => accept($move))->toThrow(ClientAreaProblem::class, 'This offer is for somebody else.');
});

it('can be turned down, called off, or left until it runs out', function () {
    $move = offer();
    $this->actingAs($this->taker)->post(route('account.moves.decline', $move))->assertRedirect(route('account.moves.show', $move));
    expect($move->refresh()->status)->toBe(DomainMoveStatus::Declined);
    Notification::assertSentTo($this->giver, DomainMoveNews::class, fn (DomainMoveNews $notice): bool => $notice->kind === DomainMoveNews::DECLINED);
    $this->get(route('account.moves.show', $move))->assertOk()->assertSee('Turned down');
    expect(fn () => accept($move))->toThrow(ClientAreaProblem::class, 'This offer is over.');

    $move = offer();
    $technical = User::factory()->create();
    $this->from->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $this->actingAs($technical)->get(route('account.moves.show', $move))->assertOk()->assertDontSee('Call the offer off');
    $this->post(route('account.moves.cancel', $move))->assertSessionHasErrorsIn('move', ['move' => 'Only the account’s owners can do this.']);
    $this->actingAs($this->giver)->post(route('account.moves.cancel', $move))->assertSessionHasNoErrors();
    expect($move->refresh()->status)->toBe(DomainMoveStatus::Cancelled);

    $move = offer();
    $this->travel(13)->days();
    $this->artisan('portfolio:close')->assertSuccessful();
    expect($move->refresh()->status)->toBe(DomainMoveStatus::Offered);

    $this->travel(2)->days();
    $this->artisan('portfolio:close')->assertSuccessful();
    expect($move->refresh()->status)->toBe(DomainMoveStatus::Expired)
        ->and($this->domain->refresh()->account_id)->toBe($this->from->id);
    Notification::assertSentTo($this->giver, DomainMoveNews::class, fn (DomainMoveNews $notice): bool => $notice->kind === DomainMoveNews::EXPIRED);
});

it('waits for the owners where they want that, before the receiver hears of it', function () {
    $this->from->update(['change_delay' => true]);
    $move = offer();
    $held = DelayedChange::query()->sole();

    expect($move->status)->toBe(DomainMoveStatus::Held)
        ->and($held->kind)->toBe(DelayedChangeKind::MoveDomains);
    Notification::assertNothingSentTo(new AnonymousNotifiable);
    $this->actingAs($this->giver)->get(route('account.moves.show', $move))->assertSee('Waiting for the owners')->assertSee('Offer oma-nimi.com to saaja@example.org');
    $this->actingAs($this->taker)->get(route('account.moves'))->assertDontSee('Offered to you');
    expect(fn () => accept($move))->toThrow(ClientAreaProblem::class, 'This offer is over.');

    $this->post(SecurityLinks::delayedChange($held, 'confirm', $this->giver))->assertOk();
    expect($move->refresh()->status)->toBe(DomainMoveStatus::Offered);
    Notification::assertSentOnDemand(DomainsOffered::class);

    // Another one that an owner stops, and one that can't be made any more when its time comes.
    app(DomainMoves::class)->cancel($move, $this->giver);
    $move = offer();
    $this->post(SecurityLinks::delayedChange(DelayedChange::query()->latest('id')->firstOrFail(), 'cancel', $this->giver))->assertOk();
    expect($move->refresh()->status)->toBe(DomainMoveStatus::Cancelled);

    $move = offer();
    $this->domain->update(['suspended_at' => now()]);
    $this->travel(25)->hours();
    $this->artisan('security:apply-delayed-changes')->assertSuccessful();

    expect($move->refresh()->status)->toBe(DomainMoveStatus::Cancelled)
        ->and(DelayedChange::query()->latest('id')->firstOrFail()->status)->toBe(DelayedChangeStatus::Failed);
});

it('moves with a new holder, whom a gTLD’s registrar records at once, without a second alert', function () {
    $holder = Contact::factory()->for($this->to)->create(['first_name' => 'Uusi', 'last_name' => 'Haltija']);

    accept(offer(), $holder);
    $change = HolderChange::query()->sole();

    expect($change->status)->toBe(HolderChangeStatus::Done)
        ->and($change->getAttribute('domain_move_id'))->toBe(DomainMove::query()->sole()->id)
        ->and($this->registry->holderOf('oma-nimi.com'))->toBe('Uusi Haltija')
        ->and($this->domain->contacts()->pluck('contacts.id')->unique()->all())->toBe([$holder->id])
        // The former holder's details, which came with the domain, are gone with the change.
        ->and($this->to->contacts()->withTrashed()->where('came_with_domain', true)->sole()->first_name)->toBe('Deleted');

    Notification::assertNotSentTo($this->taker, SecurityAlert::class);
    $this->actingAs($this->taker)->get(route('account.moves.show', DomainMove::query()->sole()))->assertSee('The new holder')->assertSee('Done');
});

it('names a new holder in the form, by the rules of the registries of these domains', function () {
    [, , $fi] = clientAreaDomain($this->registry, 'oma-nimi.fi');
    $fi->update(['account_id' => $this->from->id]);
    $move = offer([$this->domain, $fi]);

    $page = Livewire::actingAs($this->taker)->test(TakeDomains::class, ['domainMove' => $move])
        ->set('holder', 'replace')
        ->assertSee('Personal identity code')
        ->set('accepted', array_fill_keys(MOVE_TERMS, true))
        ->call('takeOver')
        ->assertSet('problem', 'Please check the holder’s details.')
        ->assertHasErrors(['contact.first_name', 'contact.fi_identity']);
    expect($this->domain->refresh()->account_id)->toBe($this->from->id);

    $page->set('contact', array_merge($page->get('contact'), [
        'type' => ContactType::Person->value, 'first_name' => 'Uusi', 'last_name' => 'Haltija', 'email' => 'saaja@example.org', 'phone' => '+358 40 123 4567',
        'address_line1' => 'Uusikatu 1', 'postal_code' => '00100', 'city' => 'Helsinki', 'country_code' => 'FI', 'fi_identity' => '131052-308T',
    ]))->call('takeOver')->assertSet('problem', null);

    expect(HolderChange::query()->where('status', HolderChangeStatus::Done->value)->count())->toBe(2)
        ->and($fi->refresh()->contacts()->firstOrFail()->displayName())->toBe('Uusi Haltija')
        ->and($fi->account_id)->toBe($this->to->id);
});
