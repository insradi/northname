<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What fraud screening (P47) decided about an order, and what a person decided afterwards.
 */
enum OrderRiskStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    /** Screening has not run yet, or is switched off. */
    case NotScreened = 'not_screened';

    /** Scored below the threshold: the order goes through untouched. */
    case Cleared = 'cleared';

    /** Scored above the threshold: paid, but nothing is registered until a person looks at it. */
    case Review = 'review';

    case Approved = 'approved';

    case Rejected = 'rejected';

    /** Nothing is registered while an order is waiting for a person. */
    public function holdsFulfilment(): bool
    {
        return $this === self::Review;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Cleared, self::Approved => 'success',
            self::Review => 'warning',
            self::Rejected => 'danger',
            self::NotScreened => 'gray',
        };
    }
}
