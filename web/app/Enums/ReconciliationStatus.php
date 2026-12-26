<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How a day's comparison between a gateway's own records and `payments` came out (P36).
 */
enum ReconciliationStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    /** Every transaction the gateway reports is recorded here, with the same amount. */
    case Balanced = 'balanced';

    /** Something is on one side only, or an amount differs. Staff have been told.  */
    case Differences = 'differences';

    /** The gateway could not be asked (no credentials, no permission, or it was unreachable). */
    case Failed = 'failed';

    public function getColor(): string
    {
        return match ($this) {
            self::Balanced => 'success',
            self::Differences => 'warning',
            self::Failed => 'danger',
        };
    }
}
