<?php

use App\Billing\BonusCredit;
use App\Billing\Income\IncomeReport;
use App\Billing\Ledger;
use App\Billing\ManualRefunds;
use App\Enums\DomainStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Filament\Resources\Accounts\Pages\ViewAccount;
use App\Filament\Resources\Payments\Pages\ViewPayment;
use App\Models\Account;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\PromoCode;
use App\Models\Refund;
use App\Models\User;
use App\Payments\OriginalMethodRefunds;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P71: credit somebody got for an invitation pays for orders like any other, but it never becomes money.
 */

beforeEach(function () {
    storefrontCatalogue();
    Notification::fake();
    $this->registry = app(BackendManager::class)->fake();
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    [$this->user, $this->account, $this->domain] = clientAreaDomain($this->registry);
    app(Ledger::class)->credit($this->account, 500, LedgerEntryType::Bonus, 'Bonus for an invitation');
});

/**
 * The bonus in the account's credit, and what can be paid out.
 *
 * @return array{0: int, 1: int}
 */
function bonusAndMoney(): array
{
    $bonus = app(BonusCredit::class);

    return [$bonus->left(test()->account), $bonus->payable(test()->account)];
}

/**
 * Credit the customer added themselves, with its payment.
 */
function addedCredit(Account $account, int $cents, PaymentGateway $gateway): Payment
{
    $order = Order::factory()->for($account)->create(['status' => OrderStatus::Completed, 'subtotal_cents' => $cents, 'total_cents' => $cents, 'paid_at' => now()]);
    OrderItem::factory()->for($order)->create(['type' => OrderItemType::CreditTopUp, 'tld_id' => null, 'domain_name' => null, 'years' => null, 'amount_cents' => $cents]);
    $request = PaymentRequest::create(['account_id' => $account->id, 'order_id' => $order->id, 'gateway' => $gateway, 'status' => PaymentRequestStatus::Paid, 'amount_cents' => $cents, 'paid_at' => now()]);
    $payment = Payment::factory()->for($account)->create(['payment_request_id' => $request->id, 'gateway' => $gateway, 'amount_cents' => $cents]);
    app(Ledger::class)->credit($account, $cents, LedgerEntryType::TopUp, 'Credit added', ['payment_id' => $payment->id, 'order_id' => $order->id]);

    return $payment;
}

/**
 * A year for the test's domain, 11,99 €, from credit.
 */
function renewFromCredit(): Payment
{
    test()->actingAs(test()->user)->post(route('account.domains.renew', test()->domain->refresh()), ['years' => 1, 'gateway' => 'account_credit', 'start_now' => '1'])->assertSessionHasNoErrors();

    return Payment::query()->where('gateway', PaymentGateway::AccountCredit->value)->latest('id')->firstOrFail();
}

it('uses the bonus first, and gives it back as one', function () {
    addedCredit($this->account, 1000, PaymentGateway::BankTransfer);
    expect(bonusAndMoney())->toBe([500, 1000]);

    // The registry refuses, so everything comes back as it was.
    $this->registry->failNext('renew', RegistryError::permanent(RegistryError::INVALID_REQUEST, 'No.'));
    renewFromCredit();
    expect(bonusAndMoney())->toBe([500, 1000]);

    // 11,99 €: the bonus and 6,99 € of what was paid in.
    $payment = renewFromCredit();
    expect(bonusAndMoney())->toBe([0, 301]);

    // Staff give the order back in two parts.
    app(ManualRefunds::class)->toCredit($payment, 300, 'Goodwill', $this->staff);
    expect(bonusAndMoney())->toBe([300, 301]);
    app(ManualRefunds::class)->toCredit($payment->refresh(), 899, 'Goodwill', $this->staff);
    expect(bonusAndMoney())->toBe([500, 1000]);
});

it('is never paid out, by any way', function () {
    $added = addedCredit($this->account, 1000, PaymentGateway::BankTransfer);
    $refunds = app(ManualRefunds::class);
    $pay = fn (int $cents): Refund => $refunds->withdrawCredit($this->account, $cents, 'Asked for it back', 'FI2112345600000785', 'Testi', $this->staff);

    expect(fn () => $pay(1001))->toThrow(LogicException::class, '€5.00 of the credit was given for invitations, which is never paid out. At most €10.00 can be.');

    // Staff see it before they type, and the amount is filled in.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::actingAs($this->staff)->test(ViewAccount::class, ['record' => $this->account->getRouteKey()])
        ->mountAction('payOutCredit')
        ->assertMountedActionModalSee(['Can be paid out: €10.00.', 'A bonus of €5.00 for invitations stays: it is never paid out.'])
        ->assertActionDataSet(['amount' => '10.00']);

    // A payment from credit, and the one that added it, go back through the account only: there the bonus stays behind.
    $paid = renewFromCredit();
    expect(fn () => $refunds->byBankTransfer($paid, 1199, 'Goodwill', 'FI2112345600000785', 'Testi', $this->staff))->toThrow(LogicException::class, 'This is account credit.')
        ->and(fn () => $refunds->byBankTransfer($added, 1000, 'Goodwill', 'FI2112345600000785', 'Testi', $this->staff))->toThrow(LogicException::class, 'This is account credit.')
        ->and(fn () => $refunds->toCredit($added, 1000, 'Goodwill', $this->staff))->toThrow(LogicException::class, 'as credit already');

    Livewire::actingAs($this->staff)->test(ViewPayment::class, ['record' => $paid->getRouteKey()])->assertActionVisible('refundToCredit')->assertActionHidden('refundByBankTransfer');
    Livewire::actingAs($this->staff)->test(ViewPayment::class, ['record' => $added->getRouteKey()])->assertActionHidden('refundToCredit')->assertActionHidden('refundByBankTransfer');

    $pay(301);
    expect(bonusAndMoney())->toBe([0, 0]);

    // With only a bonus there is nothing to pay out.
    app(Ledger::class)->credit($this->account, 500, LedgerEntryType::Bonus, 'Bonus for an invitation');
    Livewire::actingAs($this->staff)->test(ViewAccount::class, ['record' => $this->account->getRouteKey()])->assertActionHidden('payOutCredit');
});

it('doesn’t stand in for added credit that was spent and is asked back from PayPal', function () {
    $added = addedCredit($this->account, 1000, PaymentGateway::PayPal);
    renewFromCredit();
    app(Ledger::class)->credit($this->account, 5000, LedgerEntryType::Bonus, 'Bonus for an invitation');

    expect(bonusAndMoney())->toBe([5000, 301])
        ->and(fn () => app(OriginalMethodRefunds::class)->guard($added, 302))->toThrow(LogicException::class, 'already spent');
    app(OriginalMethodRefunds::class)->guard($added, 301);
});

it('says what it is on the credit page, and goes with a closed account', function () {
    $this->actingAs($this->user)->get(route('account.credit'))->assertOk()
        ->assertSeeText('Balance: €5.00')
        ->assertSeeText('€5.00 of it was a bonus for an invitation.')
        ->assertSeeText('Bonus for an invitation');

    $this->domain->update(['status' => DomainStatus::TransferredOut]);
    $this->get(route('account.privacy'))->assertOk()
        ->assertSeeText('Your bonus of €5.00 for invitations goes with the account. We don’t pay it out.')
        ->assertSeeText('Close my account');
    $this->post(route('account.privacy.close'), ['password' => 'password', 'confirm' => '1'])->assertOk()->assertSee('Your account is closed');

    expect($this->account->refresh()->closed_at)->not->toBeNull()
        ->and($this->account->creditBalanceCents())->toBe(0)
        ->and($this->account->ledgerEntries()->latest('id')->firstOrFail()->only(['type', 'amount_cents']))->toBe(['type' => LedgerEntryType::Bonus, 'amount_cents' => -500]);
});

it('shows the accountant what was given, beside the sums', function () {
    // The same renewal for 1,99 €, with a code that takes 10 € off.
    PromoCode::factory()->create(['code' => 'KYMPPI', 'percent_bp' => null, 'amount_cents' => 1000, 'actions' => ['renew']]);
    $this->actingAs($this->user)->post(route('account.domains.renew', $this->domain), ['years' => 1, 'gateway' => 'account_credit', 'start_now' => '1', 'code' => 'kymppi'])->assertSessionHasNoErrors();
    $year = app(IncomeReport::class)->forYear((int) now()->format('Y'));

    expect([$year->bonusCents, $year->discountsCents])->toBe([500, 1000])
        ->and(implode(' ', $year->notes()))->toContain('Promo codes took €10.00 off the price.')->toContain('Customers were given €5.00 of account credit for invitations.');
});
