<?php

use App\Enums\AccountRole;
use App\Enums\InvitationStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Enums\StaffRole;
use App\Filament\Resources\Invitations\InvitationResource;
use App\Filament\Resources\Invitations\Pages\ListInvitations;
use App\Invitations\InvitationRewards;
use App\Invitations\Invitations;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Invitation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\InvitationRewarded;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P71: customers who bring others. Both get credit once an order of the new one has stayed paid for 30 days, and nobody gets any
 * for inviting themselves.
 */

beforeEach(function () {
    storefrontCatalogue();
    Notification::fake();
    offerInvitations();
});

/**
 * What Settings → Billing offers for bringing somebody, in euros.
 */
function offerInvitations(bool $on = true, int $inviter = 5, int $invited = 7, int $least = 10): void
{
    $settings = app(SettingsRepository::class);

    foreach (['invitations_enabled' => $on, 'invitation_inviter_eur' => $inviter, 'invitation_invited_eur' => $invited, 'invitation_least_order_eur' => $least] as $key => $value) {
        $settings->set('billing', $key, $value, null);
    }
}

/**
 * An account whose owner shares nothing with anybody else's.
 */
function strangerWith(string $email): Account
{
    $account = Account::factory()->create(['name' => "Tili {$email}"]);
    $account->users()->attach(User::factory()->create(['email' => $email])->id, ['role' => AccountRole::Owner->value]);
    Contact::factory()->for($account)->create(['email' => $email, 'phone' => '+3584'.str_pad((string) $account->id, 8, '0', STR_PAD_LEFT), 'registration_number' => null]);

    return $account;
}

/**
 * Two strangers, one of whom came through the other's link.
 *
 * @return array{0: Invitation, 1: Account, 2: Account}
 */
function invitedStranger(string $inviter = 'kutsuja@example.org', string $invited = 'uusi@example.net'): array
{
    [$old, $new] = [strangerWith($inviter), strangerWith($invited)];
    app(Invitations::class)->link($old);
    $invitation = app(Invitations::class)->accept($new, $old->refresh()->getAttribute('invitation_code'));

    return [$invitation ?? throw new LogicException('No invitation.'), $old, $new];
}

/**
 * An order that was carried out and paid by bank so many days ago.
 *
 * @param  array<string, mixed>  $attributes
 */
function orderKept(Account $account, int $cents = 1599, int $days = 30, array $attributes = []): Order
{
    $at = now()->subDays($days);
    $order = Order::factory()->for($account)->create(['status' => OrderStatus::Completed, 'subtotal_cents' => $cents, 'total_cents' => $cents, 'placed_at' => $at, 'paid_at' => $at, 'risk_ip' => null, ...$attributes]);
    OrderItem::factory()->for($order)->create(['type' => OrderItemType::Register, 'amount_cents' => $cents, 'status' => OrderItemStatus::Completed]);
    $request = PaymentRequest::create(['account_id' => $account->id, 'order_id' => $order->id, 'gateway' => PaymentGateway::BankTransfer, 'status' => PaymentRequestStatus::Paid, 'amount_cents' => $cents, 'paid_at' => $at]);
    Payment::factory()->for($account)->create(['payment_request_id' => $request->id, 'gateway' => PaymentGateway::BankTransfer, 'status' => PaymentStatus::Completed, 'amount_cents' => $cents, 'received_at' => $at]);

    return $order;
}

function paymentOf(Order $order): Payment
{
    return Payment::query()->whereHas('paymentRequest', fn ($request) => $request->where('order_id', $order->id))->sole();
}

function giveBack(Order $order, int $cents): void
{
    Refund::create([
        'account_id' => $order->account_id, 'payment_id' => paymentOf($order)->id, 'method' => RefundMethod::BankTransfer, 'status' => RefundStatus::Completed,
        'amount_cents' => $cents, 'currency' => 'EUR', 'reason' => 'Test', 'processed_at' => now(),
    ]);
    paymentOf($order)->update(['status' => $cents === $order->total_cents ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded]);
}

function reward(): void
{
    test()->artisan('invitations:reward')->assertSuccessful();
}

it('offers nothing until a shop switches it on', function () {
    $inviter = strangerWith('kutsuja@example.org');
    app(Invitations::class)->link($inviter);
    $code = $inviter->refresh()->getAttribute('invitation_code');
    offerInvitations(on: false);

    $this->get("/r/{$code}")->assertRedirect(route('root'))->assertSessionMissing(Invitations::SESSION_KEY);
    $this->get('/en')->assertOk()->assertDontSeeText('You have been invited.');
    $this->get('/en/terms')->assertOk()->assertDontSeeText('invitation link');
    $this->get('/en/cookies')->assertOk()->assertDontSeeText('invitation');
    $this->actingAs($inviter->firstOwner())->get(route('account.invite'))->assertNotFound();
    $this->get(route('account'))->assertOk()->assertDontSee(route('account.invite'), false);

    // One whose link was opened while there still was something to get.
    expect(app(Invitations::class)->accept(strangerWith('uusi@example.net'), $code))->toBeNull();

    // Nothing to give is nothing to offer.
    offerInvitations(inviter: 0, invited: 0);
    expect(app(Invitations::class)->offered())->toBeFalse();
});

it('leads from a customer’s link to an account, and remembers what was promised that day', function () {
    $inviter = strangerWith('kutsuja@example.org');

    // Everybody in the account finds its link on the page.
    $page = $this->actingAs($inviter->firstOwner())->get(route('account.invite'))->assertOk();
    $code = (string) $inviter->refresh()->getAttribute('invitation_code');
    expect($code)->toMatch('/^[A-HJKMNP-Z2-9]{8}$/');
    $page->assertSee(url("/r/{$code}"), false)
        ->assertSeeText('When somebody opens an account through your link, this account gets €5.00 of credit and theirs gets €7.00, once an order of theirs worth at least €10.00 has been paid for 30 days.');
    $this->get(route('account'))->assertSee(route('account.invite'), false);
    $this->get('/en/terms')->assertSeeText('If somebody opens an account through your invitation link');
    $this->get('/en/cookies')->assertSeeText('remembers the invitation you came through');
    $this->post('/logout');

    // Typed in small letters it works too.
    $this->get('/r/'.strtolower($code))->assertRedirect(route('root'))->assertSessionHas(Invitations::SESSION_KEY, $code);
    $this->get('/en')->assertOk()
        ->assertSeeText('You have been invited.')
        ->assertSeeText('Open an account, and you get €7.00 of account credit once your order of at least €10.00 has been paid for 30 days.')
        ->assertSeeText('Whoever sent you the link gets credit too.');

    $this->post('/register', ['name' => 'Uusi Asiakas', 'email' => 'uusi@example.net', 'password' => 'correct-horse-battery-staple', 'password_confirmation' => 'correct-horse-battery-staple'])
        ->assertRedirect('/account')
        ->assertSessionMissing(Invitations::SESSION_KEY);

    // A change in the settings doesn't touch it.
    offerInvitations(inviter: 1, invited: 1, least: 99);
    $invited = User::query()->where('email', 'uusi@example.net')->sole()->accounts()->sole();

    expect(Invitation::query()->sole()->only(['inviter_account_id', 'invited_account_id', 'status', 'inviter_cents', 'invited_cents', 'least_order_cents']))->toBe([
        'inviter_account_id' => $inviter->id, 'invited_account_id' => $invited->id, 'status' => InvitationStatus::Waiting, 'inviter_cents' => 500, 'invited_cents' => 700, 'least_order_cents' => 1000,
    ]);
});

it('takes no notice of links that lead to nobody who may invite', function () {
    [$closed, $frozen, $fine] = [strangerWith('suljettu@example.org'), strangerWith('jaassa@example.org'), strangerWith('kutsuja@example.org')];

    foreach ([$closed, $frozen, $fine] as $account) {
        app(Invitations::class)->link($account);
    }

    $closed->update(['closed_at' => now()]);
    $frozen->forceFill(['frozen_at' => now()])->save();

    foreach (['NOBODYS2', $closed->refresh()->getAttribute('invitation_code'), $frozen->refresh()->getAttribute('invitation_code')] as $code) {
        $this->get("/r/{$code}")->assertRedirect(route('root'))->assertSessionMissing(Invitations::SESSION_KEY);
    }

    // Whoever has an account already isn't new.
    $this->actingAs($closed->users()->sole())->get('/r/'.$fine->refresh()->getAttribute('invitation_code'))->assertSessionMissing(Invitations::SESSION_KEY);
    $this->get('/r/<script>')->assertNotFound();
});

it('gives both sides their credit once an order has stayed paid for 30 days, and only once', function () {
    [$invitation, $inviter, $invited] = invitedStranger();
    $order = orderKept($invited, days: 29);

    reward();
    expect($invitation->refresh()->status)->toBe(InvitationStatus::Waiting);

    // What was promised counts, not what is offered today, nor whether anything is.
    offerInvitations(on: false, inviter: 100, invited: 100, least: 500);
    $this->travel(1)->days();
    reward();
    reward();

    expect($invitation->refresh()->status)->toBe(InvitationStatus::Paid)
        ->and($invitation->settled_at?->toDateString())->toBe(now()->toDateString())
        ->and($invitation->order()->sole()->id)->toBe($order->id)
        ->and($inviter->creditBalanceCents())->toBe(500)
        ->and($invited->creditBalanceCents())->toBe(700)
        // The inviter's entry doesn't say whose order it was.
        ->and($inviter->ledgerEntries()->sole()->only(['type', 'order_id']))->toBe(['type' => LedgerEntryType::Bonus, 'order_id' => null])
        ->and($invited->ledgerEntries()->sole()->order_id)->toBe($order->id)
        ->and(AuditLog::query()->where('event', 'invitation.rewarded')->count())->toBe(2);

    Notification::assertCount(2);
    Notification::assertSentTo($inviter->firstOwner(), InvitationRewarded::class, fn (InvitationRewarded $news): bool => $news->inviter && $news->cents === 500);
    Notification::assertSentTo($invited->firstOwner(), InvitationRewarded::class, fn (InvitationRewarded $news): bool => ! $news->inviter && $news->cents === 700);
});

it('doesn’t count an order that came to nothing, but the next one may', function (Closure $order) {
    [$invitation, $inviter, $invited] = invitedStranger();
    $order($invited);

    reward();
    expect($invitation->refresh()->status)->toBe(InvitationStatus::Waiting)
        ->and($inviter->creditBalanceCents())->toBe(0);

    orderKept($invited);
    reward();
    expect($invitation->refresh()->status)->toBe(InvitationStatus::Paid);
})->with([
    'too small' => [fn (Account $account) => orderKept($account, 999)],
    'refunded' => [fn (Account $account) => giveBack(orderKept($account), 1599)],
    'mostly refunded' => [fn (Account $account) => giveBack(orderKept($account), 700)],
    'taken back by the payer' => [fn (Account $account) => paymentOf(orderKept($account))->update(['status' => PaymentStatus::Reversed])],
    'refused by the registry' => [fn (Account $account) => orderKept($account, attributes: ['status' => OrderStatus::Failed])],
    'still looked at by staff' => [fn (Account $account) => orderKept($account, attributes: ['status' => OrderStatus::Paid, 'risk_status' => OrderRiskStatus::Review])],
    'only added credit' => [fn (Account $account) => orderKept($account, 5000)->items()->update(['type' => OrderItemType::CreditTopUp])],
    'somebody else’s' => [fn () => orderKept(strangerWith('sivullinen@example.org'))],
    'a day too young' => [fn (Account $account) => orderKept($account, days: 29)],
]);

it('counts what is left of an order that was refunded in part', function () {
    [$invitation, , $invited] = invitedStranger();
    giveBack(orderKept($invited, 2600), 1599);

    reward();
    expect($invitation->refresh()->status)->toBe(InvitationStatus::Paid);
});

it('never pays anybody for inviting themselves', function (Closure $same, string $reason, string $inviter = 'kutsuja@example.org', string $invited = 'uusi@example.net') {
    [$invitation, $old, $new] = invitedStranger($inviter, $invited);
    $same($old, $new);
    orderKept($new);

    reward();

    expect($invitation->refresh()->status)->toBe(InvitationStatus::Refused)
        ->and($invitation->reason)->toBe($reason)
        ->and($invitation->settled_at)->not->toBeNull()
        ->and($old->creditBalanceCents() + $new->creditBalanceCents())->toBe(0)
        ->and(AuditLog::query()->where('event', 'invitation.refused')->sole()->context)->toMatchArray(['reason' => $reason]);
    Notification::assertNothingSent();
})->with([
    'a member of both' => [fn (Account $old, Account $new) => $new->users()->attach($old->firstOwner()?->id, ['role' => AccountRole::Technical->value]), 'member'],
    'one mailbox with a tag' => [fn () => null, 'email', 'kutsuja@example.org', 'Kutsuja+toinen@example.org'],
    'one Gmail address with dots' => [fn () => null, 'email', 'matti.meikalainen@gmail.com', 'mattimeikalainen+2@googlemail.com'],
    'a holder with the other’s address' => [fn (Account $old, Account $new) => $new->contacts()->update(['email' => 'KUTSUJA@example.org']), 'email'],
    'one phone' => [fn (Account $old, Account $new) => [$old->contacts()->update(['phone' => '+358401234567']), $new->contacts()->update(['phone' => '+358 40 123 4567'])], 'phone'],
    'one business' => [fn (Account $old, Account $new) => [$old->contacts()->update(['registration_number' => '2834721-7', 'country_code' => 'FI']), $new->contacts()->update(['registration_number' => '28347217', 'country_code' => 'FI'])], 'business'],
    'a business by its VAT ID' => [fn (Account $old, Account $new) => [$old->contacts()->update(['registration_number' => '2834721-7', 'country_code' => 'FI']), $new->update(['vat_id' => 'FI28347217'])], 'business'],
]);

it('doesn’t take two for one because of a holder who came with a domain, or a number of another country', function () {
    [$invitation, $inviter, $invited] = invitedStranger();
    $inviter->contacts()->update(['registration_number' => '12345678', 'country_code' => 'DK']);
    $invited->contacts()->update(['registration_number' => '12345678', 'country_code' => 'CZ']);
    // The holder of a domain that was moved here from the inviter's account.
    Contact::factory()->for($invited)->create(['email' => 'kutsuja@example.org', 'came_with_domain' => true]);
    orderKept($invited);

    reward();
    expect($invitation->refresh()->status)->toBe(InvitationStatus::Paid);
});

it('has a person look where only the internet address is the same', function (string $first, string $second, bool $same) {
    $finance = User::factory()->staff(StaffRole::Finance)->withAppAuthentication()->create();
    [$invitation, $inviter, $invited] = invitedStranger();
    $inviter->firstOwner()?->forceFill(['last_login_ip' => $first])->save();
    orderKept($invited, attributes: ['risk_ip' => $second]);

    reward();
    // Nothing more happens by itself.
    reward();

    expect($invitation->refresh()->status)->toBe($same ? InvitationStatus::Review : InvitationStatus::Paid)
        ->and($inviter->creditBalanceCents())->toBe($same ? 0 : 500);
    Notification::assertSentToTimes($finance, DatabaseNotification::class, $same ? 1 : 0);

    if ($same) {
        expect($invitation->settled_at)->toBeNull()
            ->and($invitation->detail)->toStartWith('Both accounts have been used from ')
            ->and(InvitationResource::getNavigationBadge())->toBe('1');
    }
})->with([
    'the same' => ['203.0.113.9', '203.0.113.9', true],
    'another' => ['203.0.113.9', '203.0.113.10', false],
    'one home’s network' => ['2001:db8:1:2::5', '2001:db8:1:2:ffff::1', true],
    'another network' => ['2001:db8:1:2::5', '2001:db8:1:3::5', false],
    'shortened for privacy' => ['203.0.113.0/24', '203.0.113.0/24', false],
]);

it('lets staff who handle money decide', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $support = User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create();
    $finance = User::factory()->staff(StaffRole::Finance)->withAppAuthentication()->create();
    [$first, $inviter, $invited] = invitedStranger();
    [$second] = invitedStranger('kolmas@example.org', 'neljas@example.net');
    Invitation::query()->update(['status' => InvitationStatus::Review, 'reason' => 'address', 'detail' => 'Both accounts have been used from 203.0.113.9.']);

    Livewire::actingAs($support)->test(ListInvitations::class)
        ->assertCanSeeTableRecords([$first, $second])
        ->assertSee('Both accounts have been used from 203.0.113.9.')
        ->assertSee('€5.00, €7.00')
        ->assertTableActionHidden('giveInvitationCredit', $first)
        ->assertTableActionHidden('refuseInvitation', $first);

    Livewire::actingAs($finance)->test(ListInvitations::class)
        ->callTableAction('giveInvitationCredit', $first)
        ->assertHasNoTableActionErrors()
        ->assertNotified('The credit is there, and both have an email about it.')
        ->assertTableActionHidden('giveInvitationCredit', $first->refresh())
        ->callTableAction('refuseInvitation', $second, ['why' => ''])
        ->assertHasTableActionErrors(['why']);
    Livewire::actingAs($finance)->test(ListInvitations::class)
        ->callTableAction('refuseInvitation', $second, ['why' => 'One family, one name'])
        ->assertHasNoTableActionErrors();

    expect($first->status)->toBe(InvitationStatus::Paid)
        ->and($first->decidedBy()->sole()->id)->toBe($finance->id)
        ->and([$inviter->creditBalanceCents(), $invited->creditBalanceCents()])->toBe([500, 700])
        ->and($second->refresh()->only(['status', 'reason', 'detail']))->toBe(['status' => InvitationStatus::Refused, 'reason' => 'staff', 'detail' => 'One family, one name'])
        // Two people at two screens give it once.
        ->and(app(InvitationRewards::class)->give($first, null, $finance))->toBeFalse()
        ->and($inviter->creditBalanceCents())->toBe(500);
});

it('has a person look when one account brings more than usual', function () {
    config()->set('northname.invitations.most_a_year', 1);
    [$first, $inviter, $invited] = invitedStranger();
    orderKept($invited);
    reward();
    expect($first->refresh()->status)->toBe(InvitationStatus::Paid);

    $another = strangerWith('toinen@example.net');
    $second = app(Invitations::class)->accept($another, $inviter->refresh()->getAttribute('invitation_code'));
    orderKept($another);
    reward();

    expect($second?->refresh()->only(['status', 'reason']))->toBe(['status' => InvitationStatus::Review, 'reason' => 'many'])
        ->and($inviter->creditBalanceCents())->toBe(500);
});

it('gives nothing to a side that is closed or frozen', function () {
    [$invitation, $inviter, $invited] = invitedStranger();
    $inviter->forceFill(['frozen_at' => now()])->save();
    orderKept($invited);

    reward();
    expect($invitation->refresh()->only(['status', 'inviter_cents', 'invited_cents']))->toBe(['status' => InvitationStatus::Paid, 'inviter_cents' => 0, 'invited_cents' => 700])
        ->and([$inviter->creditBalanceCents(), $invited->creditBalanceCents()])->toBe([0, 700]);
    Notification::assertCount(1);
});

it('is over after a year, unless an order is still on its way to count', function () {
    [$idle] = invitedStranger();
    [$busy, , $late] = invitedStranger('kolmas@example.org', 'neljas@example.net');
    [$gone, , $left] = invitedStranger('viides@example.org', 'kuudes@example.net');
    $left->update(['closed_at' => now()]);

    reward();
    expect([$idle->refresh()->status, $gone->refresh()->status])->toBe([InvitationStatus::Waiting, InvitationStatus::Ended]);

    $this->travel(366)->days();
    orderKept($late, days: 5);
    reward();
    expect([$idle->refresh()->status, $busy->refresh()->status])->toBe([InvitationStatus::Ended, InvitationStatus::Waiting])
        ->and($idle->settled_at)->not->toBeNull();

    $this->travel(25)->days();
    reward();
    expect($busy->refresh()->status)->toBe(InvitationStatus::Paid);
});

it('tells an account how its invitations are doing, never who came', function () {
    [, $inviter, $invited] = invitedStranger();
    $second = strangerWith('toinen@example.net');
    app(Invitations::class)->accept($second, $inviter->refresh()->getAttribute('invitation_code'));
    orderKept($invited);
    reward();

    $page = readable((string) $this->actingAs($inviter->firstOwner())->get(route('account.invite'))->assertOk()->getContent());
    expect($page)->toContain('Accounts opened 2')->toContain('Still waiting 1')->toContain('Credit you got €5.00')
        ->not->toContain('uusi@example.net')->not->toContain('toinen@example.net')->not->toContain($invited->name);

    // The one who came doesn't learn it either, not even from their data.
    $data = $this->actingAs($invited->firstOwner())->post(route('account.privacy.export'), ['password' => 'password'])->assertOk();
    expect($data->json('accounts.0.invitations'))->toBe(['your_link_ends_in' => null, 'accounts_opened_through_it' => 0, 'opened_through_an_invitation' => true])
        ->and((string) $data->getContent())->not->toContain('kutsuja@example.org');
});
