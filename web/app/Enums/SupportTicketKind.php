<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What a support request is (P58, P50): something the customer asks, or their notice that they withdraw from a contract,
 * which has its own page and a deadline set by law.
 */
enum SupportTicketKind: string implements HasColor, HasLabel
{
    case Question = 'question';
    case Withdrawal = 'withdrawal';

    public function getLabel(): string
    {
        return match ($this) {
            self::Question => 'Question',
            self::Withdrawal => 'Withdrawal',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Question => 'gray',
            self::Withdrawal => 'danger',
        };
    }
}
