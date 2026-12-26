<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What happened to one line of an imported bank statement (P36).
 */
enum BankEntryStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    /** Matched a payment request and paid it, in full or in part. */
    case Matched = 'matched';

    /** Matched, but the order was already paid or gone, so the money went to account credit. */
    case Credited = 'credited';

    /** No payment request carries this reference. Staff decide what it is. */
    case Unmatched = 'unmatched';

    /** This bank archive ID was already recorded, so nothing was booked again. */
    case Duplicate = 'duplicate';

    /** Money leaving the account: kept for the record, never booked as a payment. */
    case Outgoing = 'outgoing';

    /** Staff decided this line is nothing to do with a customer payment. */
    case Ignored = 'ignored';

    public function getColor(): string
    {
        return match ($this) {
            self::Matched, self::Credited => 'success',
            self::Unmatched => 'warning',
            self::Duplicate, self::Outgoing, self::Ignored => 'gray',
        };
    }
}
