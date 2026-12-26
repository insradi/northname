<?php

use App\Enums\BankEntryStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Filament\Resources\BankEntries\Pages\ListBankEntries;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\BankStatementEntry;
use App\Models\Contact;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Tld;
use App\Models\User;
use App\Payments\Bank\BankImport;
use App\Payments\RfReference;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P36: a camt.053 file from the bank instead of staff typing every arrival in. Matching is on the creditor
 * reference, and the settlement decides what the money does, exactly as for a payment recorded by hand.
 */

beforeEach(function () {
    Notification::fake();
    app(BackendManager::class)->fake();

    $settings = app(SettingsRepository::class);
    $settings->set('billing', 'seller_name', 'Northname', null);
    $settings->set('billing', 'seller_address', 'Testikatu 1, 00100 Helsinki', null);
    $settings->set('billing', 'seller_email', 'billing@northname.example', null);

    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
});

/**
 * An order waiting for a bank transfer, with the RF reference the customer was given.
 */
function awaitingBankTransfer(int $cents = 1599, string $domain = 'tiliote.fi'): PaymentRequest
{
    $user = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($user->id, ['role' => 'owner']);

    $contact = Contact::factory()->for($account)->create(['country_code' => 'FI', 'city' => 'Helsinki']);
    $tld = Tld::query()->where('name', 'fi')->first() ?? Tld::factory()->fi()->create();

    $order = Order::factory()->for($account)->create([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'status' => OrderStatus::PendingPayment,
        'subtotal_cents' => $cents,
        'total_cents' => $cents,
    ]);

    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => $domain,
        'years' => 1,
        'amount_cents' => $cents,
        'status' => OrderItemStatus::Pending,
    ]);

    $request = PaymentRequest::query()->create([
        'account_id' => $account->id,
        'order_id' => $order->id,
        'gateway' => PaymentGateway::BankTransfer,
        'status' => PaymentRequestStatus::Open,
        'amount_cents' => $cents,
        'expires_at' => now()->addDays(7),
    ]);

    $request->update(['reference' => RfReference::forNumber(100000 + $request->id)]);

    return $request->refresh();
}

/**
 * A camt.053 file the way a Finnish bank sends one.
 *
 * @param  list<array{ref: string|null, amount: string, archive: string, debit?: bool, payer?: string, message?: string|null, currency?: string}>  $lines
 */
function camtFile(array $lines, string $iban = 'FI2112345600000785'): string
{
    $entries = '';

    foreach ($lines as $line) {
        $reference = $line['ref'] === null ? '' : <<<XML
                  <RmtInf><Strd><CdtrRefInf><Ref>{$line['ref']}</Ref></CdtrRefInf></Strd></RmtInf>
XML;
        $message = ($line['message'] ?? null) === null ? '' : '<RmtInf><Ustrd>'.$line['message'].'</Ustrd></RmtInf>';
        $indicator = ($line['debit'] ?? false) ? 'DBIT' : 'CRDT';
        $payer = $line['payer'] ?? 'Testi Maksaja';
        $currency = $line['currency'] ?? 'EUR';

        $entries .= <<<XML
          <Ntry>
            <Amt Ccy="{$currency}">{$line['amount']}</Amt>
            <CdtDbtInd>{$indicator}</CdtDbtInd>
            <Sts>BOOK</Sts>
            <BookgDt><Dt>2026-09-22</Dt></BookgDt>
            <ValDt><Dt>2026-09-22</Dt></ValDt>
            <AcctSvcrRef>{$line['archive']}</AcctSvcrRef>
            <NtryDtls><TxDtls>
              {$reference}
              {$message}
              <RltdPties><Dbtr><Nm>{$payer}</Nm></Dbtr></RltdPties>
            </TxDtls></NtryDtls>
          </Ntry>
XML;
    }

    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">
  <BkToCstmrStmt>
    <GrpHdr><MsgId>MSG-1</MsgId></GrpHdr>
    <Stmt>
      <Id>STMT-2026-186</Id>
      <FrToDt><FrDtTm>2026-09-22T00:00:00</FrDtTm><ToDtTm>2026-09-22T23:59:59</ToDtTm></FrToDt>
      <Acct><Id><IBAN>{$iban}</IBAN></Id><Ccy>EUR</Ccy></Acct>
      <Bal><Tp><CdOrPrtry><Cd>OPBD</Cd></CdOrPrtry></Tp><Amt Ccy="EUR">100.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>
      <Bal><Tp><CdOrPrtry><Cd>CLBD</Cd></CdOrPrtry></Tp><Amt Ccy="EUR">131.98</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>
{$entries}
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;
}

it('books an arrival that carries the RF reference, and starts the registration', function () {
    $request = awaitingBankTransfer();

    $statement = app(BankImport::class)->import(camtFile([
        ['ref' => (string) $request->reference, 'amount' => '15.99', 'archive' => 'ARCHIVE-1'],
    ]), 'statement.xml', $this->staff);

    $entry = $statement->entries()->sole();

    expect($statement->entry_count)->toBe(1)
        ->and($statement->matched_count)->toBe(1)
        ->and($statement->unmatched_count)->toBe(0)
        ->and($statement->account_iban)->toBe('FI2112345600000785')
        ->and($statement->opening_balance_cents)->toBe(10000)
        ->and($statement->closing_balance_cents)->toBe(13198)
        ->and($entry->status)->toBe(BankEntryStatus::Matched)
        ->and($entry->payer_name)->toBe('Testi Maksaja')
        ->and($entry->value_date?->toDateString())->toBe('2026-09-22')
        ->and($request->fresh()->status)->toBe(PaymentRequestStatus::Paid)
        ->and($request->order()->first()?->status)->not->toBe(OrderStatus::PendingPayment)
        ->and(Payment::query()->sole()->gateway_reference)->toBe('ARCHIVE-1')
        ->and(AuditLog::query()->where('event', 'bank_statement.imported')->exists())->toBeTrue();
});

it('matches the Finnish national form of the same reference, zero-padded as banks send it', function () {
    $request = awaitingBankTransfer();
    $national = substr((string) $request->reference, 4);

    $statement = app(BankImport::class)->import(camtFile([
        ['ref' => str_pad($national, 20, '0', STR_PAD_LEFT), 'amount' => '15.99', 'archive' => 'ARCHIVE-2'],
    ]), 'national.xml', $this->staff);

    expect($statement->entries()->sole()->status)->toBe(BankEntryStatus::Matched)
        ->and($request->fresh()->status)->toBe(PaymentRequestStatus::Paid);
});

it('finds a reference typed into the message when the bank sends no structured one', function () {
    $request = awaitingBankTransfer();

    $statement = app(BankImport::class)->import(camtFile([
        ['ref' => null, 'amount' => '15.99', 'archive' => 'ARCHIVE-3', 'message' => 'Maksu viite '.RfReference::format((string) $request->reference)],
    ]), 'message.xml', $this->staff);

    expect($statement->entries()->sole()->status)->toBe(BankEntryStatus::Matched)
        ->and($request->fresh()->status)->toBe(PaymentRequestStatus::Paid);
});

it('keeps a part payment open and says what is still due', function () {
    $request = awaitingBankTransfer();

    $statement = app(BankImport::class)->import(camtFile([
        ['ref' => (string) $request->reference, 'amount' => '10.00', 'archive' => 'ARCHIVE-4'],
    ]), 'partial.xml', $this->staff);

    expect($statement->entries()->sole()->note)->toContain('5.99')
        ->and($request->fresh()->status)->toBe(PaymentRequestStatus::Open);
});

it('leaves money it cannot place, and only records money going out', function () {
    $statement = app(BankImport::class)->import(camtFile([
        ['ref' => 'RF97 1234 5678', 'amount' => '20.00', 'archive' => 'ARCHIVE-5'],
        ['ref' => null, 'amount' => '3.50', 'archive' => 'ARCHIVE-6', 'debit' => true, 'message' => 'Palvelumaksu'],
    ]), 'unmatched.xml', $this->staff);

    $entries = $statement->entries()->orderBy('id')->get();

    expect($statement->unmatched_count)->toBe(1)
        ->and($entries[0]->status)->toBe(BankEntryStatus::Unmatched)
        ->and($entries[1]->status)->toBe(BankEntryStatus::Outgoing)
        ->and($entries[1]->amount_cents)->toBe(-350)
        ->and(Payment::query()->count())->toBe(0);
});

it('refuses the same file twice, and never books the same bank line twice', function () {
    $request = awaitingBankTransfer();
    $file = camtFile([['ref' => (string) $request->reference, 'amount' => '15.99', 'archive' => 'ARCHIVE-7']]);

    app(BankImport::class)->import($file, 'first.xml', $this->staff);

    expect(fn () => app(BankImport::class)->import($file, 'again.xml', $this->staff))->toThrow(RuntimeException::class);

    // A different file carrying the same line: the settlement recognises the archive ID and books nothing.
    $second = app(BankImport::class)->import(
        camtFile([['ref' => (string) $request->reference, 'amount' => '15.99', 'archive' => 'ARCHIVE-7', 'payer' => 'Sama Maksaja']]),
        'overlap.xml',
        $this->staff,
    );

    expect($second->entries()->sole()->status)->toBe(BankEntryStatus::Duplicate)
        ->and(Payment::query()->count())->toBe(1)
        ->and(BankStatement::query()->count())->toBe(2);
});

it('refuses a file that is not a camt.053 statement', function () {
    expect(fn () => app(BankImport::class)->import('<html><body>not a statement</body></html>', 'wrong.xml', $this->staff))
        ->toThrow(RuntimeException::class);

    expect(fn () => app(BankImport::class)->import('this is not xml at all', 'wrong.txt', $this->staff))
        ->toThrow(RuntimeException::class);
});

it('lets staff place a line by hand, or set it aside', function () {
    $request = awaitingBankTransfer();

    $statement = app(BankImport::class)->import(camtFile([
        ['ref' => null, 'amount' => '15.99', 'archive' => 'ARCHIVE-8', 'message' => 'Verkkotunnus'],
        ['ref' => null, 'amount' => '1.25', 'archive' => 'ARCHIVE-9', 'message' => 'Korko'],
    ]), 'byhand.xml', $this->staff);

    [$first, $second] = $statement->entries()->orderBy('id')->get()->all();

    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListBankEntries::class)
        ->assertCanSeeTableRecords([$first, $second])
        ->callTableAction('assignBankEntry', $first, ['payment_request_id' => $request->id])
        ->callTableAction('ignoreBankEntry', $second, ['note' => 'Bank interest']);

    expect($first->fresh()->status)->toBe(BankEntryStatus::Matched)
        ->and($request->fresh()->status)->toBe(PaymentRequestStatus::Paid)
        ->and($second->fresh()->status)->toBe(BankEntryStatus::Ignored)
        ->and($second->fresh()->note)->toBe('Bank interest')
        ->and(BankStatementEntry::query()->where('status', BankEntryStatus::Unmatched->value)->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'bank_entry.assigned')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'bank_entry.ignored')->exists())->toBeTrue();
});

it('imports from the command line too', function () {
    $request = awaitingBankTransfer();
    $path = storage_path('app/test-statement.xml');
    file_put_contents($path, camtFile([['ref' => (string) $request->reference, 'amount' => '15.99', 'archive' => 'ARCHIVE-10']]));

    $this->artisan('bank:import', ['file' => $path])
        ->expectsOutputToContain('1 booked')
        ->assertSuccessful();

    $this->artisan('bank:import', ['file' => $path])->assertFailed();

    unlink($path);

    expect($request->fresh()->status)->toBe(PaymentRequestStatus::Paid);
});
