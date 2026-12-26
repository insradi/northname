<?php

use App\Billing\Contracts\IssuesInvoices;
use App\Billing\InsufficientCredit;
use App\Billing\Ledger;
use App\Billing\ManualRefunds;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Filament\Resources\Accounts\Pages\ViewAccount;
use App\Filament\Resources\Payments\Pages\ViewPayment;
use App\Filament\Resources\Refunds\Pages\ListRefunds;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\CreditWithdrawn;
use App\Notifications\PaymentRefunded;
use App\Notifications\RefundedToCredit;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P36: the refunds staff make themselves. Domains are not refundable — these exist for failed
 * registrations, overpayments, unused credit and goodwill, and nothing here is offered to customers.
 */

beforeEach(function () {
    Notification::fake();

    $settings = app(SettingsRepository::class);
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', 'Testikatu 1, 00100 Helsinki', null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);

    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
});

/**
 * A paid bank-transfer order with its invoice, ready to be refunded.
 *
 * @return array{Payment, Account, User}
 */
function paidBankPayment(int $cents = 1599): array
{
    $user = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($user->id, ['role' => 'owner']);

    $contact = Contact::factory()->for($account)->create(['country_code' => 'FI', 'city' => 'Helsinki']);
    $tld = Tld::query()->where('name', 'fi')->first() ?? Tld::factory()->fi()->create();

    $order = Order::factory()->for($account)->create([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'status' => OrderStatus::Paid,
        'subtotal_cents' => $cents,
        'total_cents' => $cents,
        'paid_at' => now(),
    ]);

    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => 'palautus.fi',
        'years' => 1,
        'amount_cents' => $cents,
        'status' => OrderItemStatus::Completed,
    ]);

    $request = PaymentRequest::query()->create([
        'account_id' => $account->id,
        'order_id' => $order->id,
        'gateway' => PaymentGateway::BankTransfer,
        'status' => 'paid',
        'amount_cents' => $cents,
    ]);

    $payment = Payment::factory()->for($account)->create([
        'payment_request_id' => $request->id,
        'gateway' => PaymentGateway::BankTransfer,
        'status' => PaymentStatus::Completed,
        'amount_cents' => $cents,
    ]);

    app(IssuesInvoices::class)->issueFor($order, $payment);

    return [$payment, $account, $user];
}

it('refunds part of a payment to account credit at once, without a credit note', function () {
    [$payment, $account, $user] = paidBankPayment();

    $refund = app(ManualRefunds::class)->toCredit($payment, 599, 'Goodwill', $this->staff);

    expect($refund->method)->toBe(RefundMethod::AccountCredit)
        ->and($refund->status)->toBe(RefundStatus::Completed)
        ->and($account->creditBalanceCents())->toBe(599)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PartiallyRefunded)
        // The money is still Northname's until it is spent, so no credit note is written.
        ->and(CreditNote::query()->count())->toBe(0)
        ->and(app(ManualRefunds::class)->refundableCents($payment->fresh()))->toBe(1000)
        ->and(AuditLog::query()->where('event', 'payment.refunded_to_credit')->exists())->toBeTrue();

    Notification::assertSentTo($user, RefundedToCredit::class);
});

it('never gives back more than is left, whichever way it was given back', function () {
    [$payment] = paidBankPayment();

    app(ManualRefunds::class)->toCredit($payment, 1000, 'Part', $this->staff);

    expect(fn () => app(ManualRefunds::class)->toCredit($payment->fresh(), 600, 'Too much', $this->staff))
        ->toThrow(LogicException::class);

    // What is left is refundable by another route, and that closes the payment.
    app(ManualRefunds::class)->byBankTransfer($payment->fresh(), 599, 'Rest', 'FI21 1234 5600 0007 85', 'Testi Asiakas', $this->staff);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(app(ManualRefunds::class)->refundableCents($payment->fresh()))->toBe(0);
});

it('opens a bank transfer that waits for a person, then completes it with a credit note and an email', function () {
    [$payment, $account, $user] = paidBankPayment();

    $refund = app(ManualRefunds::class)->byBankTransfer($payment, 1599, 'Registration failed', 'fi21 1234 5600 0007 85', 'Testi Asiakas', $this->staff);

    expect($refund->status)->toBe(RefundStatus::Pending)
        ->and($refund->payout_iban)->toBe('FI2112345600000785')
        ->and($account->creditBalanceCents())->toBe(0)
        ->and(CreditNote::query()->count())->toBe(0);

    Notification::assertNothingSent();

    app(ManualRefunds::class)->markSent($refund, $this->staff, 'ARCHIVE-9');

    $refund->refresh();

    expect($refund->status)->toBe(RefundStatus::Completed)
        ->and($refund->processed_at)->not->toBeNull()
        ->and($refund->gateway_reference)->toBe('ARCHIVE-9')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        // Money left Northname, so this one is a credit note against the invoice.
        ->and(CreditNote::query()->sole()->amount_cents)->toBe(1599);

    Notification::assertSentTo($user, PaymentRefunded::class);
});

it('pays out account credit, taking it off the balance straight away', function () {
    [$payment, $account, $user] = paidBankPayment();
    app(ManualRefunds::class)->toCredit($payment, 1599, 'Registration failed', $this->staff);

    $refund = app(ManualRefunds::class)->withdrawCredit($account, 1599, 'Asked for it back', 'FI2112345600000785', 'Testi Asiakas', $this->staff);

    // Gone from the balance at once, so it cannot be spent while the transfer is being made.
    expect($refund->method)->toBe(RefundMethod::CreditWithdrawal)
        ->and($refund->status)->toBe(RefundStatus::Pending)
        ->and($account->creditBalanceCents())->toBe(0);

    app(ManualRefunds::class)->markSent($refund, $this->staff);

    // A withdrawal is not a correction of a sale, so it writes no credit note.
    expect($refund->fresh()->status)->toBe(RefundStatus::Completed)
        ->and(CreditNote::query()->count())->toBe(0);

    Notification::assertSentTo($user, CreditWithdrawn::class);
});

it('refuses to pay out credit the account does not have', function () {
    [, $account] = paidBankPayment();

    expect(fn () => app(ManualRefunds::class)->withdrawCredit($account, 5000, 'Too much', 'FI2112345600000785', 'Testi', $this->staff))
        ->toThrow(InsufficientCredit::class);

    expect(Refund::query()->count())->toBe(0);
});

it('puts the credit back when a withdrawal is cancelled', function () {
    [$payment, $account] = paidBankPayment();
    app(ManualRefunds::class)->toCredit($payment, 1599, 'Registration failed', $this->staff);

    $refund = app(ManualRefunds::class)->withdrawCredit($account, 1599, 'Asked for it back', 'FI2112345600000785', 'Testi', $this->staff);
    app(ManualRefunds::class)->cancel($refund, $this->staff, 'Wrong IBAN');

    expect($refund->fresh()->status)->toBe(RefundStatus::Failed)
        ->and($account->creditBalanceCents())->toBe(1599)
        ->and(app(Ledger::class)->balance($account))->toBe(1599)
        ->and($account->ledgerEntries()->latest('id')->value('type'))->toBe(LedgerEntryType::Adjustment);
});

it('makes a cancelled bank refund refundable again', function () {
    [$payment] = paidBankPayment();

    $refund = app(ManualRefunds::class)->byBankTransfer($payment, 1599, 'Goodwill', 'FI2112345600000785', 'Testi', $this->staff);

    expect(app(ManualRefunds::class)->refundableCents($payment->fresh()))->toBe(0);

    app(ManualRefunds::class)->cancel($refund, $this->staff, 'Customer changed their mind');

    expect(app(ManualRefunds::class)->refundableCents($payment->fresh()))->toBe(1599)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Completed);
});

it('will not mark a refund sent twice', function () {
    [$payment] = paidBankPayment();
    $refund = app(ManualRefunds::class)->byBankTransfer($payment, 1599, 'Goodwill', 'FI2112345600000785', 'Testi', $this->staff);

    app(ManualRefunds::class)->markSent($refund, $this->staff);

    expect(fn () => app(ManualRefunds::class)->markSent($refund->fresh(), $this->staff))->toThrow(LogicException::class)
        ->and(CreditNote::query()->count())->toBe(1);
});

it('gives staff the refund actions in the admin, and nothing to customers', function () {
    [$payment, $account] = paidBankPayment();

    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewPayment::class, ['record' => $payment->getRouteKey()])
        ->assertActionVisible('refundToCredit')
        ->assertActionVisible('refundByBankTransfer')
        ->callAction('refundToCredit', ['amount' => '15.99', 'reason' => 'Registration failed']);

    expect($account->creditBalanceCents())->toBe(1599);

    // The payout is opened from the account, and appears in the refunds work list.
    Livewire::test(ViewAccount::class, ['record' => $account->getRouteKey()])
        ->callAction('payOutCredit', [
            'amount' => '15.99',
            'payout_iban' => 'FI2112345600000785',
            'payout_name' => 'Testi Asiakas',
            'reason' => 'You asked us to pay it out',
        ]);

    $refund = Refund::query()->where('method', RefundMethod::CreditWithdrawal->value)->sole();

    expect($account->creditBalanceCents())->toBe(0);

    Livewire::test(ListRefunds::class)
        ->assertCanSeeTableRecords([$refund])
        ->callTableAction('markSent', $refund, ['bank_reference' => 'ARCHIVE-1']);

    expect($refund->fresh()->status)->toBe(RefundStatus::Completed);

    // Customers have no way to ask for a refund: it is always a staff decision.
    $this->actingAs(User::factory()->create())->get('/admin/refunds')->assertForbidden();
});
