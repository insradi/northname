<?php

namespace App\Enums;

/**
 * What a customer is written about a name they watch (P65): each once until the name is kept after all and it starts
 * again. The first three have the same values as their stages (WatchStage).
 */
enum WatchNews: string
{
    case Expired = 'expired';

    case Redemption = 'redemption';

    case Deleting = 'deleting';

    case Free = 'free';

    /** It was about to become free, we said so, and it won't. */
    case Kept = 'kept';
}
