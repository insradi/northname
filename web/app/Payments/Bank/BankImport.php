<?php

namespace App\Payments\Bank;

use App\Enums\BankEntryStatus;
use App\Enums\PaymentGateway;
use App\Models\BankStatement;
use App\Models\BankStatementEntry;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Payments\PaymentSettlement;
use App\Payments\RfReference;
use App\Payments\Settlement;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Importing a camt.053 file from the bank (P36), instead of staff typing every arrival in by hand.
 *
 * Each incoming line is matched on its creditor reference — the RF reference Northname printed on the payment
 * instructions, or the Finnish national form of the same number, which is what some payers type. A match is handed
 * to `PaymentSettlement`, exactly as a staff member recording a payment would, so a part payment, an overpayment or
 * a payment for an order that has closed all behave the same way. A line nobody can place stays `unmatched` for
 * staff to deal with; money leaving the account is only recorded.
 *
 * The same file cannot be imported twice (its SHA-256 is stored), and neither can the same bank line: the bank's
 * archive ID is the payment's gateway reference, which the settlement already refuses to record a second time.
 */
class BankImport
{
    public function __construct(
        private readonly Camt053Parser $parser,
        private readonly PaymentSettlement $settlement,
    ) {}

    public function import(string $xml, string $fileName, ?User $staff = null): BankStatement
    {
        $hash = hash('sha256', $xml);

        if (BankStatement::query()->where('file_hash', $hash)->exists()) {
            throw new RuntimeException('This file has already been imported.');
        }

        $parsed = $this->parser->parse($xml);

        $statement = BankStatement::create([
            'file_name' => mb_substr($fileName, 0, 190),
            'file_hash' => $hash,
            'statement_id' => $parsed['statement_id'],
            'account_iban' => $parsed['account_iban'],
            'currency' => $parsed['currency'],
            'from_date' => $parsed['from_date'],
            'to_date' => $parsed['to_date'],
            'opening_balance_cents' => $parsed['opening_balance_cents'],
            'closing_balance_cents' => $parsed['closing_balance_cents'],
            'imported_by' => $staff?->id,
        ]);

        foreach ($parsed['entries'] as $entry) {
            $this->record($statement, $entry, $staff);
        }

        $statement->update([
            'entry_count' => $statement->entries()->count(),
            'matched_count' => $statement->entries()->whereIn('status', [BankEntryStatus::Matched->value, BankEntryStatus::Credited->value])->count(),
            'unmatched_count' => $statement->entries()->where('status', BankEntryStatus::Unmatched->value)->count(),
        ]);

        Audit::record('bank_statement.imported', $staff, [
            'statement' => $statement->uuid,
            'file_name' => $statement->file_name,
            'entries' => $statement->entry_count,
            'matched' => $statement->matched_count,
            'unmatched' => $statement->unmatched_count,
        ]);

        return $statement->refresh();
    }

    /**
     * Books a line staff have placed themselves, on a payment request they chose.
     */
    public function assign(BankStatementEntry $entry, PaymentRequest $request, User $staff): BankEntryStatus
    {
        if ($entry->status !== BankEntryStatus::Unmatched) {
            throw new InvalidArgumentException('Only a line nobody could place can be assigned.');
        }

        if ($entry->amount_cents <= 0) {
            throw new InvalidArgumentException('Only money arriving can pay a payment request.');
        }

        $status = $this->settle($entry, $request, $staff);

        Audit::record('bank_entry.assigned', $staff, [
            'entry_id' => $entry->id,
            'payment_request' => $request->uuid,
            'amount_cents' => $entry->amount_cents,
            'outcome' => $status->value,
        ], $request->account_id);

        return $status;
    }

    /**
     * Marks a line as nothing to do with a customer payment (interest, a fee, the owner's own transfer).
     */
    public function ignore(BankStatementEntry $entry, User $staff, string $note): void
    {
        if ($entry->status !== BankEntryStatus::Unmatched) {
            throw new InvalidArgumentException('Only a line nobody could place can be set aside.');
        }

        $entry->update(['status' => BankEntryStatus::Ignored, 'note' => mb_substr($note, 0, 255)]);
        $entry->statement()->first()?->decrement('unmatched_count');

        Audit::record('bank_entry.ignored', $staff, ['entry_id' => $entry->id, 'note' => mb_substr($note, 0, 200)]);
    }

    /**
     * The open payment request a reference belongs to. Both forms of the number match: the RF reference Northname
     * printed, and the Finnish national reference some payers type instead.
     */
    public function requestFor(?string $reference): ?PaymentRequest
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        $candidates = [RfReference::normalize($reference)];

        if (preg_match('/^\d+$/', $candidates[0]) === 1) {
            try {
                $candidates[] = RfReference::fromNational($candidates[0]);
            } catch (InvalidArgumentException) {
                // Not a reference number at all; the RF candidate alone will simply not match.
            }
        }

        return PaymentRequest::query()
            ->where('gateway', PaymentGateway::BankTransfer->value)
            ->whereIn('reference', $candidates)
            ->latest('id')
            ->first();
    }

    /**
     * @param  array{bank_reference: string, amount_cents: int, currency: string, value_date: string|null, reference: string|null, payer_name: string|null, message: string|null}  $data
     */
    private function record(BankStatement $statement, array $data, ?User $staff): void
    {
        $entry = $statement->entries()->create([
            'bank_reference' => mb_substr($data['bank_reference'], 0, 120),
            'value_date' => $data['value_date'],
            'amount_cents' => $data['amount_cents'],
            'currency' => $data['currency'],
            'reference' => $data['reference'] === null ? null : mb_substr($data['reference'], 0, 40),
            'payer_name' => $data['payer_name'] === null ? null : mb_substr($data['payer_name'], 0, 190),
            'message' => $data['message'] === null ? null : mb_substr($data['message'], 0, 255),
            'status' => BankEntryStatus::Unmatched,
        ]);

        if ($data['amount_cents'] <= 0) {
            $entry->update(['status' => BankEntryStatus::Outgoing]);

            return;
        }

        // A payment in another currency is left for staff: what reached the euro account is not what the line says.
        if ($data['currency'] !== $statement->currency) {
            $entry->update(['note' => 'Not in '.$statement->currency.'.']);

            return;
        }

        $request = $this->requestFor($data['reference']);

        if ($request === null) {
            return;
        }

        $this->settle($entry, $request, $staff);
    }

    private function settle(BankStatementEntry $entry, PaymentRequest $request, ?User $staff): BankEntryStatus
    {
        $settlement = DB::transaction(fn (): Settlement => $this->settlement->receive(
            $request,
            $entry->amount_cents,
            $entry->bank_reference,
            $entry->value_date === null ? null : CarbonImmutable::parse($entry->value_date),
            [],
            $staff,
        ));

        $status = match ($settlement->outcome) {
            Settlement::CREDITED => BankEntryStatus::Credited,
            Settlement::DUPLICATE => BankEntryStatus::Duplicate,
            default => BankEntryStatus::Matched,
        };

        $entry->update([
            'status' => $status,
            'payment_request_id' => $request->id,
            'payment_id' => $settlement->payment->id,
            'note' => $settlement->outcome === Settlement::PARTIAL
                ? 'Part payment; '.number_format($settlement->remainingCents / 100, 2).' EUR still due.'
                : $entry->note,
        ]);

        return $status;
    }
}
