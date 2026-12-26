<?php

namespace App\Models;

use App\Enums\BankEntryStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a bank statement (P36).
 *
 * @property BankEntryStatus $status
 * @property string $bank_reference
 * @property string|null $reference
 * @property string|null $payer_name
 * @property int $amount_cents
 * @property Carbon|null $value_date
 */
#[Fillable([
    'bank_statement_id', 'bank_reference', 'value_date', 'amount_cents', 'currency', 'reference', 'payer_name',
    'message', 'status', 'payment_request_id', 'payment_id', 'note',
])]
class BankStatementEntry extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BankEntryStatus::class,
            'value_date' => 'date',
            'amount_cents' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<BankStatement, $this>
     */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    /**
     * @return BelongsTo<PaymentRequest, $this>
     */
    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
