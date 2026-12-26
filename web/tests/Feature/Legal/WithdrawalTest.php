<?php

use App\Checkout\Agreements;
use App\Checkout\Withdrawals;
use App\Enums\AccountRole;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\PaymentStatus;
use App\Enums\SupportTicketKind;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Notifications\SupportRequestReceived;
use App\Notifications\WithdrawalReceived;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/*
 * P50: withdrawing from an order made online (Consumer Protection Act 6:14-6:19 §).
 */

beforeEach(function () {
    storefrontCatalogue();
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('payments', 'bank_account_name', 'Northname', null);
    $settings->set('payments', 'bank_iban', 'FI21 1234 5600 0007 85', null);
    $settings->set('payments', 'bank_bic', 'NDEAFIHH', null);

    $this->user = User::factory()->create(['name' => 'Maija Meikäläinen']);
    $this->account = Account::factory()->create();
    $this->account->users()->attach($this->user->id, ['role' => AccountRole::Owner->value]);
});

/**
 * An order with one item, waiting for payment unless said otherwise.
 */
function withdrawalOrder(Account $account, User $user, OrderStatus $status = OrderStatus::PendingPayment, OrderItemStatus $item = OrderItemStatus::Pending, OrderItemType $type = OrderItemType::Register, bool $asked = true): Order
{
    $order = Order::factory()->for($account)->create(['user_id' => $user->id, 'status' => $status, 'total_cents' => 1199, 'expires_at' => now()->addDay()]);
    $order->items()->create(['type' => $type, 'domain_name' => $type === OrderItemType::CreditTopUp ? null : 'peruttava.com', 'years' => 1, 'amount_cents' => 1199, 'status' => $item]);

    if ($asked) {
        $order->agreements()->create(['key' => Agreements::START_NOW, 'version' => '2026-12-22', 'url' => 'https://northname.test/en/refunds#withdrawal', 'accepted_at' => now()]);
    }

    PaymentRequest::create([
        'account_id' => $account->id,
        'order_id' => $order->id,
        'gateway' => PaymentGateway::BankTransfer,
        'status' => $status === OrderStatus::PendingPayment ? PaymentRequestStatus::Open : PaymentRequestStatus::Paid,
        'amount_cents' => 1199,
        'expires_at' => now()->addDay(),
    ]);

    return $order;
}

function withdrawalText(WithdrawalReceived $notification, object $to): string
{
    return html_entity_decode(strip_tags((string) $notification->toMail($to)->render()), ENT_QUOTES | ENT_HTML5);
}

it('takes a notice from anyone without signing in, and confirms at once what it said and when', function () {
    $staff = User::factory()->staff()->create();
    $this->travelTo(CarbonImmutable::parse('2026-12-22 13:05:00', 'UTC'));

    $this->get('/en/withdraw')->assertOk()->assertSee('Confirm withdrawal');

    $this->post('/en/withdraw', ['name' => 'Ville Vieras', 'email' => 'Ville@example.org', 'order_number' => '1a2b3c4d', 'domains' => "ääkkönen.fi\nexample.com"])
        ->assertRedirect('/en/withdraw')
        ->assertSessionHas('withdrawal_sent');

    $ticket = SupportTicket::query()->sole();

    expect($ticket->kind)->toBe(SupportTicketKind::Withdrawal)
        ->and($ticket->account_id)->toBeNull()
        ->and($ticket->email)->toBe('ville@example.org')
        ->and($ticket->subject)->toBe('Withdrawal from order 1A2B3C4D')
        ->and($ticket->messages()->sole()->body)->toBe("I withdraw from my contract with Northname.\nOrder: 1A2B3C4D\nDomains: ääkkönen.fi, example.com\nName: Ville Vieras");

    Notification::assertSentOnDemand(WithdrawalReceived::class, function (WithdrawalReceived $notification, array $channels, AnonymousNotifiable $to) use ($ticket): bool {
        $text = withdrawalText($notification, $to);

        return $to->routes['mail'] === 'ville@example.org'
            && ! $notification->cancelled
            && str_contains($text, '22 December 2026')
            && str_contains($text, '15:05')
            && str_contains($text, 'Order: 1A2B3C4D')
            && str_contains($text, 'ääkkönen.fi, example.com')
            && str_contains($text, 'Name: Ville Vieras')
            && str_contains($text, 'within 14 days')
            && str_contains((string) $notification->toMail($to)->subject, $ticket->reference());
    });

    // One confirmation, not the support desk's as well; and staff hear about it.
    Notification::assertNotSentTo(new AnonymousNotifiable, SupportRequestReceived::class);
    Notification::assertSentTo($staff, DatabaseNotification::class, fn (DatabaseNotification $alert): bool => str_contains((string) json_encode($alert->toDatabase($staff)), 'withdraws from a contract'));
});

it('cancels an order nobody has paid as soon as its customer withdraws', function () {
    $order = withdrawalOrder($this->account, $this->user);

    $this->actingAs($this->user)->get('/en/withdraw?order='.OrderPlaced::number($order))
        ->assertOk()
        ->assertSee('Your name: Maija Meikäläinen.')
        ->assertSee('value="'.OrderPlaced::number($order).'"', false);

    $this->actingAs($this->user)->post('/en/withdraw', ['order_number' => OrderPlaced::number($order)])->assertRedirect('/en/withdraw');

    $order->refresh();
    $ticket = SupportTicket::query()->sole();

    expect($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->items()->sole()->status)->toBe(OrderItemStatus::Cancelled)
        ->and($order->paymentRequests()->sole()->status)->toBe(PaymentRequestStatus::Cancelled)
        ->and($ticket->order_id)->toBe($order->id)
        ->and($ticket->account_id)->toBe($this->account->id)
        ->and(AuditLog::query()->where('event', 'order.withdrawn')->count())->toBe(1);

    Notification::assertSentTo($this->user, WithdrawalReceived::class, fn (WithdrawalReceived $notification): bool => $notification->cancelled
        && str_contains(withdrawalText($notification, $this->user), 'We have cancelled it, and you owe nothing.'));
});

it('leaves anything paid, partly paid or partly withdrawn from to staff', function () {
    $paid = withdrawalOrder($this->account, $this->user, OrderStatus::Paid);
    $partlyPaid = withdrawalOrder($this->account, $this->user);
    Payment::factory()->for($this->account)->create(['payment_request_id' => $partlyPaid->paymentRequests()->sole()->id, 'gateway' => PaymentGateway::BankTransfer, 'status' => PaymentStatus::Completed, 'amount_cents' => 500]);
    $twoDomains = withdrawalOrder($this->account, $this->user);

    $this->actingAs($this->user);
    $this->post('/en/withdraw', ['order_number' => OrderPlaced::number($paid)])->assertSessionHasNoErrors();
    $this->post('/en/withdraw', ['order_number' => OrderPlaced::number($partlyPaid)])->assertSessionHasNoErrors();
    $this->post('/en/withdraw', ['order_number' => OrderPlaced::number($twoDomains), 'domains' => 'peruttava.com'])->assertSessionHasNoErrors();

    expect($paid->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($partlyPaid->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and($twoDomains->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and(SupportTicket::query()->where('kind', SupportTicketKind::Withdrawal->value)->pluck('order_id')->all())->toBe([$paid->id, $partlyPaid->id, $twoDomains->id]);

    Notification::assertSentToTimes($this->user, WithdrawalReceived::class, 3);

    // The customer finds the notice in their account, like any other request.
    $this->get(route('account.support'))->assertSee('Withdrawal from order '.OrderPlaced::number($paid));
});

it('never touches somebody else’s order, whatever number is given', function () {
    $order = withdrawalOrder($this->account, $this->user);
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->post('/en/withdraw', ['order_number' => OrderPlaced::number($order)])->assertSessionHasNoErrors();
    auth()->logout();
    $this->post('/en/withdraw', ['name' => 'Joku Muu', 'email' => $this->user->email, 'order_number' => OrderPlaced::number($order)])->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and(SupportTicket::query()->whereNull('order_id')->whereNull('account_id')->count())->toBe(2);
});

it('gives orders placed in the same minute numbers of their own, and withdraws from the right one', function () {
    $this->freezeTime();
    $first = withdrawalOrder($this->account, $this->user);
    $second = withdrawalOrder($this->account, $this->user);

    expect(OrderPlaced::number($first))->toMatch('/^[0-9A-F]{8}$/')->not->toBe(OrderPlaced::number($second));

    $this->actingAs($this->user)->post('/en/withdraw', ['order_number' => strtolower(OrderPlaced::number($second))])->assertSessionHasNoErrors();

    expect($first->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and($second->fresh()->status)->toBe(OrderStatus::Cancelled);
});

it('leaves it to a person should two orders ever share a number', function () {
    $first = withdrawalOrder($this->account, $this->user);
    $second = withdrawalOrder($this->account, $this->user);
    $second->forceFill(['uuid' => substr($second->uuid, 0, -8).substr($first->uuid, -8)])->save();

    $this->actingAs($this->user)->post('/en/withdraw', ['order_number' => OrderPlaced::number($first)])->assertSessionHasNoErrors();

    expect($first->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and($second->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and(SupportTicket::query()->sole()->order_id)->toBeNull();
});

it('offers withdrawal while the days run and something is left to withdraw from', function (OrderStatus $status, OrderItemStatus $item, OrderItemType $type, bool $asked, bool $offered) {
    $order = withdrawalOrder($this->account, $this->user, $status, $item, $type, $asked);

    expect(Withdrawals::available($order))->toBe($offered);

    $page = $this->actingAs($this->user)->get(route('account.orders.show', $order->uuid))->assertOk();
    $offered ? $page->assertSee('Withdraw from this order') : $page->assertDontSee('Withdraw from this order');

    $this->travel(18)->days();

    expect(Withdrawals::available($order))->toBeFalse();
})->with([
    'waiting for payment' => [OrderStatus::PendingPayment, OrderItemStatus::Pending, OrderItemType::Register, true, true],
    'being registered' => [OrderStatus::Provisioning, OrderItemStatus::Provisioning, OrderItemType::Register, true, true],
    'registered, as asked' => [OrderStatus::Completed, OrderItemStatus::Completed, OrderItemType::Register, true, false],
    'registered without being asked to start' => [OrderStatus::Completed, OrderItemStatus::Completed, OrderItemType::Register, false, true],
    'renewed, as asked' => [OrderStatus::Completed, OrderItemStatus::Completed, OrderItemType::Renew, true, false],
    'credit added' => [OrderStatus::Completed, OrderItemStatus::Completed, OrderItemType::CreditTopUp, false, true],
    'cancelled' => [OrderStatus::Cancelled, OrderItemStatus::Cancelled, OrderItemType::Register, true, false],
    'expired unpaid' => [OrderStatus::Expired, OrderItemStatus::Cancelled, OrderItemType::Register, true, false],
]);

it('counts fourteen days in Finnish time, and through a weekend', function (string $placed, string $last) {
    $order = Order::factory()->for($this->account)->create(['user_id' => $this->user->id, 'placed_at' => CarbonImmutable::parse($placed, 'UTC')]);

    expect(Withdrawals::deadline($order)->format('Y-m-d H:i e'))->toBe($last);
})->with([
    'a weekday' => ['2026-12-08 10:00', '2026-12-22 23:59 Europe/Helsinki'],
    'past midnight in Finland' => ['2026-12-08 22:30', '2026-12-23 23:59 Europe/Helsinki'],
    'ending on a Saturday' => ['2026-12-05 10:00', '2026-12-21 23:59 Europe/Helsinki'],
    'ending on a Sunday' => ['2026-12-06 10:00', '2026-12-21 23:59 Europe/Helsinki'],
]);

it('offers no withdrawal from an automatic renewal, which nobody ordered anew', function () {
    $order = withdrawalOrder($this->account, $this->user, OrderStatus::Provisioning, OrderItemStatus::Provisioning, OrderItemType::Renew, asked: false);
    $order->update(['user_id' => null]);

    expect(Withdrawals::available($order))->toBeFalse();
});

it('says what is missing or wrong instead of dropping a notice', function (array $form, string $field) {
    $this->from('/en/withdraw')
        ->post('/en/withdraw', [...['name' => 'Ville Vieras', 'email' => 'ville@example.org', 'order_number' => '1A2B3C4D'], ...$form])
        ->assertRedirect('/en/withdraw')
        ->assertSessionHasErrors($field);

    expect(SupportTicket::query()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'a link for a name' => [['name' => 'Win at www.example.com'], 'name'],
    'no email' => [['email' => ''], 'email'],
    'neither order nor domains' => [['order_number' => ''], 'order_number'],
    'not an order number' => [['order_number' => 'SR-000042'], 'order_number'],
    'not a domain' => [['domains' => 'hello there'], 'domains'],
    'the hidden field for robots' => [['website' => 'http://spam.example'], 'website'],
]);

it('takes a notice that names only the domains', function () {
    $this->post('/fi/withdraw', ['name' => 'Ville Vieras', 'email' => 'ville@example.org', 'domains' => 'example.fi'])->assertSessionHasNoErrors();

    $ticket = SupportTicket::query()->sole();

    expect($ticket->subject)->toBe('Sopimuksen peruuttaminen')
        ->and($ticket->locale)->toBe('fi')
        ->and($ticket->domain_name)->toBe('example.fi');

    Notification::assertSentOnDemand(WithdrawalReceived::class, fn (WithdrawalReceived $notification): bool => $notification->locale === 'fi');
});

it('stops confirming to one address after ten notices in a day', function () {
    foreach (range(1, 10) as $index) {
        $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$index}"])
            ->post('/en/withdraw', ['name' => 'Ville Vieras', 'email' => 'ville@example.org', 'order_number' => '1A2B3C4D'])
            ->assertSessionHasNoErrors();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->post('/en/withdraw', ['name' => 'Ville Vieras', 'email' => 'ville@example.org', 'order_number' => '1A2B3C4D'])
        ->assertSessionHasErrors('email');
});
