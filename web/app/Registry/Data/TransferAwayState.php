<?php

namespace App\Registry\Data;

/**
 * A transfer away as the registry reports it (P49). Pending is the only state that can still be denied.
 */
enum TransferAwayState: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Completed = 'completed';
    case Closed = 'closed';
}
