<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What was practised (P56, docs/runbooks/drills.md), or done for real.
 */
enum DrillKind: string implements HasLabel
{
    case Rebuild = 'rebuild';
    case Move = 'move';
    case Alerts = 'alerts';
    case Tabletop = 'tabletop';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Rebuild => 'Rebuilt from a backup, as a rehearsal',
            self::Move => 'A real move or recovery',
            self::Alerts => 'Something stopped on purpose, to see the alert',
            self::Tabletop => 'Talked through: what if …',
            self::Other => 'Something else',
        };
    }

    /**
     * Whether it shows that the shop can be brought back from its backup, which is what the half-yearly reminder is about.
     */
    public function provesRecovery(): bool
    {
        return $this === self::Rebuild || $this === self::Move;
    }
}
