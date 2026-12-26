<?php

use App\Billing\Contracts\IssuesInvoices;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Filament\Pages\OssReportPage;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\VatRates\Pages\CreateVatRate;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Tld;
use App\Models\User;
use App\Models\VatRate;
use App\Settings\SettingsRepository;
use Database\Seeders\VatRatesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * P35's admin screens: the VAT rates staff maintain, the quarterly OSS figures, and the e-invoice downloads that
 * only exist while that switch is on.
 */

beforeEach(function () {
    $this->seed(VatRatesSeeder::class);
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $settings = app(SettingsRepository::class);
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', "Testikatu 1\n00100 Helsinki", null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);
});

function invoicedOrder(): Invoice
{
    $account = Account::factory()->create();
    $user = User::factory()->create();
    $account->users()->attach($user->id, ['role' => 'owner']);

    $contact = Contact::factory()->for($account)->create(['country_code' => 'FI', 'city' => 'Helsinki']);
    $tld = Tld::query()->where('name', 'fi')->first() ?? Tld::factory()->fi()->create();

    $order = Order::factory()->for($account)->create([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'status' => OrderStatus::Paid,
        'subtotal_cents' => 1599,
        'total_cents' => 1599,
        'paid_at' => now(),
    ]);

    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => 'lasku.fi',
        'years' => 1,
        'amount_cents' => 1599,
        'status' => OrderItemStatus::Completed,
    ]);

    $request = PaymentRequest::query()->create([
        'account_id' => $account->id,
        'order_id' => $order->id,
        'gateway' => PaymentGateway::BankTransfer,
        'status' => 'paid',
        'amount_cents' => 1599,
    ]);

    $payment = Payment::factory()->for($account)->create([
        'payment_request_id' => $request->id,
        'amount_cents' => 1599,
    ]);

    app(IssuesInvoices::class)->issueFor($order, $payment);

    return Invoice::query()->sole();
}

it('opens the billing screens for staff', function (string $path) {
    $this->get($path)->assertOk();
})->with([
    '/admin/vat-rates',
    '/admin/oss-report',
    '/admin/invoices',
    // P36
    '/admin/refunds',
    '/admin/bank-statements',
    '/admin/bank-lines',
    '/admin/reconciliation',
]);

it('keeps customers out of the billing screens', function () {
    $this->actingAs(User::factory()->create())->get('/admin/vat-rates')->assertForbidden();
});

it('adds a VAT rate, in percent', function () {
    Livewire::test(CreateVatRate::class)
        ->fillForm([
            'country_code' => 'DE',
            'type' => 'standard',
            'rate_bp' => '20.00',
            'valid_from' => '2027-01-01',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(VatRate::query()->where('country_code', 'DE')->where('valid_from', '2027-01-01')->value('rate_bp'))->toBe(2000);
});

it('shows the e-invoice downloads only while e-invoicing is on', function () {
    $invoice = invoicedOrder();

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertActionVisible('pdf')
        ->assertActionHidden('einvoice_finvoice')
        ->assertActionHidden('einvoice_peppol');

    app(SettingsRepository::class)->set('billing', 'einvoicing_enabled', true, null);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertActionVisible('einvoice_finvoice')
        ->assertActionVisible('einvoice_peppol');
});

it('shows the quarter being declared and downloads it as CSV', function () {
    Livewire::test(OssReportPage::class)
        ->assertSet('year', (int) now()->subMonths(3)->year)
        ->assertSet('quarter', (int) now()->subMonths(3)->quarter)
        ->call('download')
        ->assertFileDownloaded();
});
