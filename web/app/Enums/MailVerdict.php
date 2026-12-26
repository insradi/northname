<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What became of a message to a forwarded address (P62). Customers read it through App\MailForwarding\ForwardTexts.
 */
enum MailVerdict: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Forwarded = 'forwarded';

    /** Forwarded, although the filter thought it looked like spam. */
    case Marked = 'marked';

    /** Clear spam: refused while it was being delivered, so the sender's server knows. */
    case Refused = 'refused';

    /** The outgoing mail server wouldn't take it. */
    case Failed = 'failed';

    /** The mailbox it went to refused it later. */
    case Bounced = 'bounced';

    /** Whoever reads the mailbox marked it as spam. */
    case Complained = 'complained';

    /** It had been through this address before. */
    case Loop = 'loop';

    /** This installation doesn't send there (staging). */
    case Held = 'held';

    public function getColor(): string
    {
        return match ($this) {
            self::Forwarded => 'success',
            self::Marked, self::Held => 'warning',
            self::Failed, self::Bounced, self::Complained => 'danger',
            self::Refused, self::Loop => 'gray',
        };
    }
}
