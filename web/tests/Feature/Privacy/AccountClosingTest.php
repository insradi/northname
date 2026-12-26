<?php

use App\Billing\Ledger;
use App\Enums\AccountRole;
use App\Enums\DomainStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LedgerEntryType;
use App\Models\AuditLog;
use App\Models\DomainMove;
use App\Models\Invoice;
use App\Models\NameWatch;
use App\Models\User;
use App\Notifications\AccountClosed;
use App\Portfolio\DomainMoves;
use App\Portfolio\HolderChanges;
use App\Privacy\Anonymiser;
use App\Registry\BackendManager;
use Illuminate\Support\Facades\Notification;

// The team page asks for the password first (P51).
beforeEach(fn () => $this->withSession(['auth.password_confirmed_at' => time()]));

/*
 * P57: a customer downloads their data or closes their account from Account → Your data. Closing waits for what is
 * still running, stops sign-in at once, and the retention run anonymises them a month later; invoices stay.
 */

beforeEach(function () {
    Notification::fake();
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
});

it('lists what has to happen before the account can close, and won’t close it until then', function () {
    [$user, $account] = clientAreaDomain($this->registry);
    app(Ledger::class)->credit($account, 500, LedgerEntryType::Adjustment, 'Goodwill');

    // A second account of theirs where someone else works too.
    [$colleague, $team] = clientAreaDomain($this->registry, 'tiimi.com', account: ['name' => 'Tiimi Oy']);
    $team->users()->detach($colleague->id);
    $team->users()->attach($user->id, ['role' => AccountRole::Owner->value]);
    $team->users()->attach($colleague->id, ['role' => AccountRole::Technical->value]);

    $this->actingAs($user)->get(route('account.privacy'))
        ->assertOk()
        ->assertSee('Oma Oy still has 1 domain with us.')
        ->assertSee('Oma Oy has €5.00 of account credit.')
        ->assertSee('You are the only owner of Tiimi Oy, and others work in it.')
        ->assertDontSee('Close my account');

    $this->actingAs($user)->post(route('account.privacy.close'), ['password' => 'password', 'confirm' => '1'])
        ->assertRedirect(route('account.privacy'));

    expect($user->refresh()->isClosed())->toBeFalse()
        ->and($account->refresh()->closed_at)->toBeNull();
});

it('closes the account, signs the customer out for good, and anonymises them a month later while invoices stay', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    $domain->update(['status' => DomainStatus::TransferredOut]);
    $buyer = ['name' => 'Oma Oy', 'email' => $user->email, 'country' => 'FI'];
    $invoice = Invoice::query()->create([
        'account_id' => $account->id, 'series' => 'NN', 'number' => 1, 'full_number' => 'NN-2026-000001', 'status' => InvoiceStatus::Issued,
        'currency' => 'EUR', 'subtotal_cents' => 1599, 'vat_cents' => 0, 'total_cents' => 1599, 'vat_scheme' => 'none',
        'seller' => ['name' => 'Northname'], 'buyer' => $buyer, 'locale' => 'fi', 'issued_at' => now(),
    ]);

    // They also work in someone else's account: they leave it, and it stays.
    [, $shared] = clientAreaDomain($this->registry, 'jaettu.com');
    $shared->users()->attach($user->id, ['role' => AccountRole::Technical->value]);
    // Names they watch (P65): gone with their account, kept in the other one.
    NameWatch::factory()->for($account)->for($user)->create(['domain' => 'haave.example']);
    NameWatch::factory()->for($shared)->for($user)->create(['domain' => 'yhteinen.example']);

    $this->actingAs($user)->get(route('account.privacy'))->assertSee('Close my account');

    $this->actingAs($user)->post(route('account.privacy.close'), ['password' => 'password', 'confirm' => '1'])
        ->assertOk()
        ->assertSee('Your account is closed');

    $this->assertGuest();

    expect($user->refresh()->isClosed())->toBeTrue()
        ->and($account->refresh()->closed_at)->not->toBeNull()
        ->and($user->roleIn($shared))->toBeNull()
        ->and($shared->refresh()->closed_at)->toBeNull()
        ->and(NameWatch::query()->pluck('domain')->all())->toBe(['yhteinen.example'])
        ->and(NameWatch::query()->sole()->reader()?->id)->toBe($shared->firstOwner()?->id)
        ->and(AuditLog::query()->where('event', 'user.closed')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'account.closed')->where('account_id', $account->id)->exists())->toBeTrue();

    Notification::assertSentTo($user, AccountClosed::class);

    // Signing in again is refused.
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();

    // A month later the retention run removes them; the invoice keeps what the bookkeeping needs.
    $this->travel(31)->days();
    $this->artisan('retention:apply')->assertSuccessful();

    expect($user->refresh()->email)->toBe("deleted-{$user->id}@anonymised.invalid")
        ->and($user->anonymised_at)->not->toBeNull()
        ->and($account->refresh()->name)->toBe('Closed account')
        ->and($account->contacts()->count())->toBe(0)
        ->and($invoice->refresh()->getAttribute('buyer'))->toBe($buyer);
});

it('asks for the password again before closing the account or downloading the data', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);
    $domain->update(['status' => DomainStatus::Deleted]);

    $this->actingAs($user)->post(route('account.privacy.close'), ['password' => 'wrong-password', 'confirm' => '1'])
        ->assertSessionHasErrorsIn('close', ['password']);
    $this->actingAs($user)->post(route('account.privacy.close'), ['password' => 'password'])
        ->assertSessionHasErrorsIn('close', ['confirm']);
    $this->actingAs($user)->post(route('account.privacy.export'), ['password' => 'wrong-password'])
        ->assertSessionHasErrorsIn('export', ['password']);

    expect($user->refresh()->isClosed())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'account.data_exported')->exists())->toBeFalse();
});

it('downloads what Northname holds about the customer as JSON, without identity codes or transfer codes', function () {
    [$user, $account, $domain] = clientAreaDomain($this->registry);
    NameWatch::factory()->for($account)->for($user)->create(['domain' => 'haave.example']);
    $domain->contacts()->sole()->update(['registry_data' => ['fi_identity' => '131052-308T']]);
    $domain->update(['auth_code' => 'SALAINEN-KOODI-123']);

    $response = $this->actingAs($user)->post(route('account.privacy.export'), ['password' => 'password'])
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="northname-data-'.now()->format('Y-m-d').'.json"')
        ->assertHeader('Cache-Control', 'no-store, private');

    expect($response->json('you.email'))->toBe($user->email)
        ->and($response->json('accounts.0.name'))->toBe('Oma Oy')
        ->and($response->json('accounts.0.domains.0.name'))->toBe('oma-nimi.com')
        ->and($response->json('accounts.0.watched_names.0.name'))->toBe('haave.example')
        ->and($response->json('accounts.0.holders.0.identity_data_on_file'))->toBeTrue()
        ->and((string) $response->getContent())->not->toContain('131052-308T')
        ->and((string) $response->getContent())->not->toContain('SALAINEN-KOODI-123')
        ->and(AuditLog::query()->where('event', 'account.data_exported')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('lets go of an account whose domains went to somebody else, and forgets whom an offer was for', function () {
    [$giver, $from, $domain] = clientAreaDomain($this->registry);
    [$taker, $to] = clientAreaDomain($this->registry, 'saajan.com', account: ['name' => 'Saaja Oy']);
    $moves = app(DomainMoves::class);
    $moves->accept($moves->start($from, $giver, [$domain], (string) $taker->email, true, 'password', null)->refresh(), $taker, $to, null, ['our_terms', 'dynadot_terms', 'icann_registrant_rights']);
    app(HolderChanges::class)->ask($domain->refresh(), $taker, $to->contacts()->own()->sole(), 'password', null);

    // Both sides find it in their data: whom it went to, and where it came from.
    $given = $this->actingAs($giver)->post(route('account.privacy.export'), ['password' => 'password'])->assertOk();
    $taken = $this->actingAs($taker)->post(route('account.privacy.export'), ['password' => 'password'])->assertOk();

    expect($given->json('accounts.0.domains'))->toBe([])
        ->and($given->json('accounts.0.domains_given_to_other_accounts.0'))->toMatchArray(['to' => $taker->email, 'domains' => ['oma-nimi.com'], 'status' => 'accepted'])
        ->and($taken->json('accounts.0.domains_taken_from_other_accounts.0.from'))->toBe('Oma Oy')
        ->and($taken->json('accounts.0.changes_of_holder.0'))->toMatchArray(['domain' => 'oma-nimi.com', 'status' => 'done'])
        ->and($taken->json('domains_offered_to_you.0.domains'))->toBe(['oma-nimi.com']);

    $this->actingAs($giver)->post(route('account.privacy.close'), ['password' => 'password', 'confirm' => '1'])->assertOk()->assertSee('Your account is closed');

    // The giver keeps their record of the move when the receiver is gone, but not who that was.
    app(Anonymiser::class)->user($taker);
    expect(DomainMove::query()->sole()->to_email)->toBeNull();
});

it('doesn’t let anyone add a closed customer to a team', function () {
    [$owner, $account] = clientAreaDomain($this->registry);
    $closed = User::factory()->create(['closed_at' => now()]);

    $this->actingAs($owner)->post(route('account.team.store'), ['email' => $closed->email, 'role' => AccountRole::Technical->value])
        ->assertSessionHasErrorsIn('addMember', ['email']);

    expect($closed->roleIn($account))->toBeNull();
});
