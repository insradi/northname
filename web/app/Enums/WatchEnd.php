<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

/**
 * Why we stopped watching a name (P65). One the customer stops is deleted at once.
 */
enum WatchEnd: string implements HasLabel
{
    use HasHeadlineLabel;

    /** It became free, and the customer was told. */
    case Free = 'free';

    /** Its year was over, and nobody asked us to go on. */
    case Time = 'time';

    /** The account has the name itself by now. */
    case Yours = 'yours';
}
