<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an email in the mail log got to (P44). The first four are decided when it is sent; the last three come later
 * from the provider (Amazon SES through SNS).
 */
enum MailStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Sent = 'sent';
    case Failed = 'failed';

    /** Not sent: staging delivers only to the addresses in Settings → Email. */
    case Held = 'held';

    /** Written to the application log only, because delivery is set to the log. */
    case Logged = 'logged';

    case Delivered = 'delivered';
    case Bounced = 'bounced';
    case Complained = 'complained';

    public function getColor(): string
    {
        return match ($this) {
            self::Sent => 'info',
            self::Delivered => 'success',
            self::Held, self::Logged => 'gray',
            self::Failed, self::Bounced, self::Complained => 'danger',
        };
    }
}
