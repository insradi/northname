<?php

use App\Billing\Contracts\IssuesInvoices;
use App\Billing\Invoices\EInvoice;
use App\Billing\Invoices\NumberSequence;
use App\Billing\Vat\OssReport;
use App\Billing\Vat\VatEngine;
use App\Billing\Vat\VatRates;
use App\Enums\ContactType;
use App\Enums\InvoiceStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Enums\VatScheme;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\Tld;
use App\Models\User;
use App\Settings\SettingsRepository;
use Database\Seeders\VatRatesSeeder;
use Illuminate\Support\Facades\Http;

/*
 * P35: invoices are issued only when an order is paid, numbered without gaps, and carry the VAT decision with the
 * evidence behind it. With VAT switched off (production today) no VAT is charged and VIES is never called.
 */

beforeEach(function () {
    $this->seed(VatRatesSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', "Testikatu 1\n00100 Helsinki", null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);
    $settings->set('billing', 'invoice_footer', 'No VAT charged.', null);

    Http::preventStrayRequests();
});

function vatOn(): void
{
    app(SettingsRepository::class)->set('billing', 'vat_enabled', true, null);
}

/**
 * A paid order for one .fi domain, with the holder in the given country.
 */
function paidOrder(string $country = 'FI', array $accountAttributes = [], int $amountCents = 1599): array
{
    $user = User::factory()->create();
    $account = Account::factory()->create($accountAttributes);
    $account->users()->attach($user->id, ['role' => 'owner']);

    $contact = Contact::factory()->for($account)->create([
        'type' => ($accountAttributes['vat_id'] ?? null) === null ? ContactType::Person : ContactType::Organization,
        'country_code' => $country,
        'city' => 'Helsinki',
    ]);

    $tld = Tld::query()->where('name', 'fi')->first() ?? Tld::factory()->fi()->create();

    $order = Order::factory()->for($account)->create([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'status' => OrderStatus::Paid,
        'subtotal_cents' => $amountCents,
        'total_cents' => $amountCents,
        'paid_at' => now(),
    ]);

    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => 'lasku.fi',
        'years' => 1,
        'amount_cents' => $amountCents,
        'status' => OrderItemStatus::Completed,
    ]);

    $request = PaymentRequest::query()->create([
        'account_id' => $account->id,
        'order_id' => $order->id,
        'gateway' => PaymentGateway::BankTransfer,
        'status' => 'paid',
        'amount_cents' => $amountCents,
    ]);

    $payment = Payment::factory()->for($account)->create([
        'payment_request_id' => $request->id,
        'amount_cents' => $amountCents,
    ]);

    return [$order, $payment, $account, $user];
}

it('issues an invoice for a paid order, without VAT while VAT is switched off', function () {
    [$order, $payment] = paidOrder();

    app(IssuesInvoices::class)->issueFor($order, $payment);

    $invoice = Invoice::query()->sole();
    $line = $invoice->lines()->sole();

    expect($invoice->full_number)->toBe('NN-'.now()->year.'-000001')
        ->and($invoice->status)->toBe(InvoiceStatus::Issued)
        ->and($invoice->vat_scheme)->toBe(VatScheme::None)
        ->and($invoice->subtotal_cents)->toBe(1599)
        ->and($invoice->vat_cents)->toBe(0)
        ->and($invoice->total_cents)->toBe(1599)
        ->and($invoice->seller['name'])->toBe('Northname')
        ->and($invoice->buyer['city'])->toBe('Helsinki')
        ->and($invoice->vat_evidence['reason'])->toBe('vat_switched_off')
        ->and($line->description)->toContain('lasku.fi')
        ->and($line->vat_rate_bp)->toBe(0)
        ->and($line->total_cents)->toBe(1599);
});

it('numbers invoices without gaps and never invoices an order twice', function () {
    [$first, $firstPayment] = paidOrder();
    [$second, $secondPayment] = paidOrder();

    app(IssuesInvoices::class)->issueFor($first, $firstPayment);
    app(IssuesInvoices::class)->issueFor($first, $firstPayment);
    app(IssuesInvoices::class)->issueFor($second, $secondPayment);

    expect(Invoice::query()->count())->toBe(2)
        ->and(Invoice::query()->orderBy('id')->pluck('number')->all())->toBe([1, 2])
        ->and(app(NumberSequence::class)->next('NN'))->toBe(3);
});

it('charges Finnish VAT to a customer in Finland when VAT is switched on', function () {
    vatOn();
    [$order, $payment] = paidOrder('FI');

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();

    // 15,99 € including 25.5 % VAT: 12,74 € net + 3,25 € VAT.
    expect($invoice->vat_scheme)->toBe(VatScheme::Domestic)
        ->and($invoice->lines()->value('vat_rate_bp'))->toBe(2550)
        ->and($invoice->subtotal_cents)->toBe(1274)
        ->and($invoice->vat_cents)->toBe(325)
        ->and($invoice->total_cents)->toBe(1599);
});

it('zero-rates an EU business whose VAT ID VIES confirms, and keeps the proof', function () {
    vatOn();
    Http::fake(['*/vies/*' => Http::response(['isValid' => true, 'name' => 'Kund AB', 'requestIdentifier' => 'WAPIAAA'])]);
    [$order, $payment] = paidOrder('SE', ['vat_id' => 'SE556677889901']);

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();

    expect($invoice->vat_scheme)->toBe(VatScheme::ReverseCharge)
        ->and($invoice->vat_cents)->toBe(0)
        ->and($invoice->subtotal_cents)->toBe(1599)
        ->and($invoice->vat_evidence['vies']['valid'])->toBeTrue()
        ->and($invoice->vat_evidence['vies']['request_identifier'])->toBe('WAPIAAA');
});

it('charges the customer’s own rate through OSS to an EU consumer', function () {
    vatOn();
    [$order, $payment] = paidOrder('DE');

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();

    expect($invoice->vat_scheme)->toBe(VatScheme::Oss)
        ->and($invoice->lines()->value('vat_rate_bp'))->toBe(1900)
        ->and($invoice->vat_cents)->toBe(255);
});

it('charges the customer’s own rate when VIES cannot be reached', function () {
    vatOn();
    Http::fake(['*/vies/*' => Http::response('gateway timeout', 504)]);
    [$order, $payment] = paidOrder('SE', ['vat_id' => 'SE556677889901']);

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();

    expect($invoice->vat_scheme)->toBe(VatScheme::Oss)
        ->and($invoice->lines()->value('vat_rate_bp'))->toBe(2500)
        ->and($invoice->vat_evidence['reason'])->toBe('vies_unreachable');
});

it('charges the rate of the country the seller is in, wherever that is in the EU', function () {
    vatOn();
    config()->set('northname.shop.country', 'EE');
    $engine = app(VatEngine::class);
    $rates = app(VatRates::class);

    [$home] = paidOrder('EE');
    [$abroad] = paidOrder('FI');

    expect($engine->forOrder($home)->scheme)->toBe(VatScheme::Domestic)
        ->and($engine->forOrder($home)->rateBp)->toBe($rates->standardBp('EE'))
        ->and($engine->forOrder($abroad)->scheme)->toBe(VatScheme::Oss)
        ->and($engine->forOrder($abroad)->rateBp)->toBe($rates->standardBp('FI'));
});

it('refuses to charge VAT for a seller outside the EU', function () {
    vatOn();
    config()->set('northname.shop.country', 'NO');
    [$order] = paidOrder('FI');

    expect(fn () => app(VatEngine::class)->forOrder($order))->toThrow(RuntimeException::class, 'a seller in the EU');
});

it('charges no EU VAT outside the EU', function () {
    vatOn();
    [$order, $payment] = paidOrder('US');

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();

    expect($invoice->vat_scheme)->toBe(VatScheme::NonEu)
        ->and($invoice->vat_cents)->toBe(0);
});

it('never calls VIES while VAT is switched off', function () {
    [$order, $payment] = paidOrder('SE', ['vat_id' => 'SE556677889901']);

    app(IssuesInvoices::class)->issueFor($order, $payment);

    expect(Invoice::query()->sole()->vat_scheme)->toBe(VatScheme::None);
    Http::assertNothingSent();
});

it('writes a credit note for a refund to the payment method, once', function () {
    [$order, $payment, $account] = paidOrder();
    app(IssuesInvoices::class)->issueFor($order, $payment);

    $refund = Refund::query()->create([
        'account_id' => $account->id,
        'payment_id' => $payment->id,
        'order_item_id' => $order->items()->value('id'),
        'method' => RefundMethod::OriginalMethod,
        'status' => RefundStatus::Completed,
        'amount_cents' => 1599,
        'currency' => 'EUR',
        'reason' => 'Customer asked',
        'processed_at' => now(),
    ]);

    app(IssuesInvoices::class)->creditNoteFor($refund);
    app(IssuesInvoices::class)->creditNoteFor($refund);

    $note = CreditNote::query()->sole();

    expect($note->full_number)->toBe('CN-'.now()->year.'-000001')
        ->and($note->amount_cents)->toBe(1599)
        ->and($note->vat_cents)->toBe(0)
        ->and($note->invoice_id)->toBe(Invoice::query()->value('id'))
        ->and(Invoice::query()->sole()->status)->toBe(InvoiceStatus::Credited);
});

it('writes no credit note for a refund to account credit', function () {
    [$order, $payment, $account] = paidOrder();
    app(IssuesInvoices::class)->issueFor($order, $payment);

    $refund = Refund::query()->create([
        'account_id' => $account->id,
        'payment_id' => $payment->id,
        'method' => RefundMethod::AccountCredit,
        'status' => RefundStatus::Completed,
        'amount_cents' => 1599,
        'currency' => 'EUR',
        'processed_at' => now(),
    ]);

    app(IssuesInvoices::class)->creditNoteFor($refund);

    expect(CreditNote::query()->count())->toBe(0);
});

it('does not invoice, but warns staff, when the seller details are missing', function () {
    $settings = app(SettingsRepository::class);

    foreach (['seller_name', 'seller_address', 'seller_email'] as $key) {
        $settings->set('billing', $key, null, null);
    }

    [$order, $payment] = paidOrder();
    User::factory()->staff()->create();

    app(IssuesInvoices::class)->issueFor($order, $payment);

    expect(Invoice::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'invoice.not_issued')->sole()->context['missing_settings'])
        ->toBe(['Seller name', 'Seller address', 'Seller contact email']);
});

it('renders the invoice as a PDF in the customer’s language, for that account only', function () {
    [$order, $payment, $account, $user] = paidOrder();
    $order->update(['user_id' => $user->id]);
    $user->update(['locale' => 'fi']);

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();

    expect($invoice->locale)->toBe('fi');

    $response = $this->actingAs($user)->get(route('account.invoices.download', $invoice));
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $pdf = $response->getContent();

    expect(substr($pdf, 0, 4))->toBe('%PDF')
        ->and(strlen($pdf))->toBeGreaterThan(3000);

    // Someone else's invoice is not found at all.
    $this->actingAs(User::factory()->create())
        ->get(route('account.invoices.download', $invoice))
        ->assertNotFound();
});

it('lists a customer’s invoices', function () {
    [$order, $payment, $account, $user] = paidOrder();
    app(IssuesInvoices::class)->issueFor($order, $payment);

    $this->actingAs($user)->get(route('account.invoices'))
        ->assertOk()
        ->assertSee(Invoice::query()->value('full_number'));
});

/*
 * The quarterly One Stop Shop figures: what was sold to consumers in each EU country, at which rate, and how much
 * VAT that means. Credit notes come off in the quarter they were issued in.
 */

function refundedToPayPal(Order $order, Payment $payment, int $amountCents = 1599): Refund
{
    return Refund::query()->create([
        'account_id' => $order->account_id,
        'payment_id' => $payment->id,
        'order_item_id' => $order->items()->value('id'),
        'method' => RefundMethod::OriginalMethod,
        'status' => RefundStatus::Completed,
        'amount_cents' => $amountCents,
        'currency' => 'EUR',
        'reason' => 'Customer asked',
        'processed_at' => now(),
    ]);
}

it('adds up a quarter’s OSS sales per country and rate', function () {
    vatOn();
    $this->travelTo('2026-04-10 10:00:00');

    [$first, $firstPayment] = paidOrder('DE');
    [$second, $secondPayment] = paidOrder('DE');
    [$third, $thirdPayment] = paidOrder('ES');

    foreach ([[$first, $firstPayment], [$second, $secondPayment], [$third, $thirdPayment]] as [$order, $payment]) {
        app(IssuesInvoices::class)->issueFor($order, $payment);
    }

    app(IssuesInvoices::class)->creditNoteFor(refundedToPayPal($first, $firstPayment));

    // The next quarter's sale belongs to the next return.
    $this->travelTo('2026-07-02 10:00:00');
    [$later, $laterPayment] = paidOrder('DE');
    app(IssuesInvoices::class)->issueFor($later, $laterPayment);
    $this->travelBack();

    $report = app(OssReport::class)->forQuarter(2026, 2);

    // 15,99 € twice at Germany's 19 %: 13,44 € net each, less the one that was refunded.
    expect($report['from'])->toBe('2026-04-01')
        ->and($report['to'])->toBe('2026-06-30')
        ->and($report['rows'])->toHaveCount(2)
        ->and($report['rows'][0])->toMatchArray(['country' => 'DE', 'rate_bp' => 1900, 'net_cents' => 1344, 'vat_cents' => 255, 'invoices' => 2])
        ->and($report['rows'][1])->toMatchArray(['country' => 'ES', 'rate_bp' => 2100, 'net_cents' => 1321, 'vat_cents' => 278, 'invoices' => 1])
        ->and($report['totals'])->toBe(['net_cents' => 2665, 'vat_cents' => 533]);

    expect(app(OssReport::class)->csv(2026, 2))
        ->toContain('country;vat_rate_percent;net_eur;vat_eur;invoices')
        ->toContain('DE;19.00;13.44;2.55;2')
        ->toContain('TOTAL;;26.65;5.33;');
});

it('exports the quarter from the command line', function () {
    vatOn();
    $this->travelTo('2026-04-10 10:00:00');
    [$order, $payment] = paidOrder('DE');
    app(IssuesInvoices::class)->issueFor($order, $payment);
    $this->travelBack();

    $this->artisan('billing:oss-export', ['--year' => 2026, '--quarter' => 2])
        ->expectsOutputToContain('DE;19.00;13.44;2.55;1')
        ->assertSuccessful();

    $this->artisan('billing:oss-export', ['--quarter' => 9])->assertFailed();
});

/*
 * E-invoices are optional and off by default (by choice). Nothing about them is shown while the switch is off.
 */

function eInvoicingOn(): void
{
    $settings = app(SettingsRepository::class);
    $settings->set('billing', 'einvoicing_enabled', true, null);
    $settings->set('billing', 'einvoice_address', '003712345678', null);
    $settings->set('billing', 'einvoice_operator', 'BAWCFI22', null);
    $settings->set('billing', 'peppol_id', '0216:12345678', null);
    $settings->set('billing', 'seller_business_id', '1234567-8', null);
}

it('offers no e-invoices while the switch is off', function () {
    [$order, $payment] = paidOrder();
    app(IssuesInvoices::class)->issueFor($order, $payment);

    expect(app(EInvoice::class)->enabled())->toBeFalse()
        ->and(app(EInvoice::class)->deliverable(Invoice::query()->sole()))->toBeFalse();
});

it('writes a Finvoice 3.0 file with the routing both operators need', function () {
    eInvoicingOn();
    [$order, $payment, $account] = paidOrder('FI', ['vat_id' => 'FI87654321']);
    $account->update(['einvoice_address' => '003787654321', 'einvoice_operator' => 'OKOYFIHH']);

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();
    $eInvoice = app(EInvoice::class);

    expect($eInvoice->deliverable($invoice))->toBeTrue()
        ->and($eInvoice->fileName($invoice, EInvoice::FINVOICE))->toBe($invoice->full_number.'-finvoice.xml');

    $xml = new SimpleXMLElement($eInvoice->render($invoice, EInvoice::FINVOICE));

    expect((string) $xml['Version'])->toBe('3.0')
        ->and((string) $xml->MessageTransmissionDetails->MessageSenderDetails->FromIdentifier)->toBe('003712345678')
        ->and((string) $xml->MessageTransmissionDetails->MessageSenderDetails->FromIntermediator)->toBe('BAWCFI22')
        ->and((string) $xml->MessageTransmissionDetails->MessageReceiverDetails->ToIdentifier)->toBe('003787654321')
        ->and((string) $xml->MessageTransmissionDetails->MessageReceiverDetails->ToIntermediator)->toBe('OKOYFIHH')
        ->and((string) $xml->SellerPartyDetails->SellerPartyIdentifier)->toBe('1234567-8')
        ->and((string) $xml->SellerPartyDetails->SellerOrganisationName)->toBe('Northname')
        ->and((string) $xml->BuyerPartyDetails->BuyerPartyIdentifier)->toBe('FI87654321')
        ->and((string) $xml->InvoiceDetails->InvoiceNumber)->toBe($invoice->full_number)
        ->and((string) $xml->InvoiceDetails->InvoiceTotalVatIncludedAmount)->toBe('15.99')
        ->and($xml->InvoiceRow)->toHaveCount(1)
        ->and((string) $xml->InvoiceRow[0]->ArticleName)->toContain('lasku.fi');
});

it('writes a Peppol BIS 3.0 file with the right tax category', function () {
    eInvoicingOn();
    vatOn();
    Http::fake(['*/vies/*' => Http::response(['isValid' => true, 'name' => 'Kund AB', 'requestIdentifier' => 'WAPIAAA'])]);
    [$order, $payment, $account] = paidOrder('SE', ['vat_id' => 'SE556677889901']);
    $account->update(['einvoice_address' => '0007:5566778899']);

    app(IssuesInvoices::class)->issueFor($order, $payment);
    $invoice = Invoice::query()->sole();

    $xml = new SimpleXMLElement(app(EInvoice::class)->render($invoice, EInvoice::PEPPOL));
    $cbc = $xml->children('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
    $cac = $xml->children('urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
    $supplier = $cac->AccountingSupplierParty->children('urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2')->Party;
    $customer = $cac->AccountingCustomerParty->children('urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2')->Party;
    $category = $cac->TaxTotal->children('urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2')->TaxSubtotal
        ->children('urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2')->TaxCategory;

    expect((string) $cbc->CustomizationID)->toContain('urn:cen.eu:en16931:2017')
        ->and((string) $cbc->ID)->toBe($invoice->full_number)
        ->and((string) $cbc->InvoiceTypeCode)->toBe('380')
        ->and((string) $cbc->DocumentCurrencyCode)->toBe('EUR')
        ->and((string) $supplier->children('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2')->EndpointID)->toBe('12345678')
        ->and((string) $customer->children('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2')->EndpointID)->toBe('5566778899')
        // Reverse charge: category AE at 0 %, with the reason a tax authority expects to read.
        ->and((string) $category->children('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2')->ID)->toBe('AE')
        ->and((string) $category->children('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2')->Percent)->toBe('0.00')
        ->and((string) $category->children('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2')->TaxExemptionReason)->toContain('Reverse charge');
});

it('refuses an e-invoice format it does not know', function () {
    eInvoicingOn();
    [$order, $payment] = paidOrder();
    app(IssuesInvoices::class)->issueFor($order, $payment);

    app(EInvoice::class)->render(Invoice::query()->sole(), 'ubl-1');
})->throws(RuntimeException::class);

it('saves the customer’s billing details, and hides the e-invoice fields while the switch is off', function () {
    [$order, $payment, $account, $user] = paidOrder();

    $this->actingAs($user)->get(route('account.billing'))
        ->assertOk()
        ->assertSee(__('VAT ID'))
        ->assertDontSee(__('E-invoice address'));

    $this->actingAs($user)->put(route('account.billing.update'), [
        'vat_id' => 'fi 8765 4321',
        'einvoice_address' => '003787654321',
    ])->assertRedirect(route('account.billing'));

    $account->refresh();

    // The VAT ID is tidied up; the e-invoice address is not stored while the switch is off.
    expect($account->vat_id)->toBe('FI87654321')
        ->and($account->einvoice_address)->toBeNull();

    eInvoicingOn();

    $this->actingAs($user)->get(route('account.billing'))->assertOk()->assertSee(__('E-invoice address'));

    $this->actingAs($user)->put(route('account.billing.update'), [
        'vat_id' => 'FI87654321',
        'einvoice_address' => '003787654321',
        'einvoice_operator' => 'OKOYFIHH',
    ])->assertRedirect(route('account.billing'));

    expect($account->refresh()->einvoice_address)->toBe('003787654321');

    // No country code in front: not a VAT ID, and the customer is told rather than quietly ignored.
    $this->actingAs($user)->put(route('account.billing.update'), ['vat_id' => '87654321'])
        ->assertSessionHasErrors('vat_id');
});
