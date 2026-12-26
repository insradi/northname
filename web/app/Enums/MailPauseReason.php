<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

/**
 * Why an address or a mailbox gets no forwarded mail for now (P62). Customers read it through
 * App\MailForwarding\ForwardTexts.
 */
enum MailPauseReason: string implements HasLabel
{
    use HasHeadlineLabel;

    /** The mailbox refuses what we send it. */
    case Bounces = 'bounces';

    /** Whoever reads the mailbox marks forwarded messages as spam. */
    case Complaints = 'complaints';

    /** Most of what arrives at the address looks like spam. */
    case Spam = 'spam';

    /** Staff paused it, because of a report for instance. */
    case Staff = 'staff';
}
