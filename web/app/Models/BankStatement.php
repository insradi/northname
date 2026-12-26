<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One imported camt.053 bank statement (P36). The file hash refuses the same file twice.
 *
 * @property string $file_name
 * @property string|null $account_iban
 * @property int $entry_count
 * @property int $matched_count
 * @property int $unmatched_count
 * @property Carbon|null $from_date
 * @property Carbon|null $to_date
 */
#[Fillable([
    'uuid', 'file_name', 'file_hash', 'statement_id', 'account_iban', 'currency', 'from_date', 'to_date',
    'opening_balance_cents', 'closing_balance_cents', 'entry_count', 'matched_count', 'unmatched_count', 'imported_by',
])]
class BankStatement extends Model
{
    use HasUuids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'opening_balance_cents' => 'integer',
            'closing_balance_cents' => 'integer',
            'entry_count' => 'integer',
            'matched_count' => 'integer',
            'unmatched_count' => 'integer',
        ];
    }

    /**
     * @return HasMany<BankStatementEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(BankStatementEntry::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}
