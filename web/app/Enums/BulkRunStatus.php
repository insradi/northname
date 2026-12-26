<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

/**
 * Where one thing done to many domains stands (P66). Finished means that every domain has been taken in hand; what the
 * registry still works on shows on the domains themselves.
 */
enum BulkRunStatus: string implements HasLabel
{
    use HasHeadlineLabel;

    /** The domains are chosen; the customer hasn't said what exactly yet. */
    case Draft = 'draft';

    /** Waits for the account's owners (the change delay, P49). */
    case Held = 'held';
    case Running = 'running';
    case Finished = 'finished';
    case Cancelled = 'cancelled';
}
