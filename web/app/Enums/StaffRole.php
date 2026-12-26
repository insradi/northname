<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A staff member's role (P55). Everyone sees everything in the admin; the role decides what they may change.
 * A staff member without a role counts as read-only.
 */
enum StaffRole: string implements HasColor, HasLabel
{
    case Owner = 'owner';
    case Support = 'support';
    case Finance = 'finance';
    case ReadOnly = 'read_only';

    public function allows(StaffAbility $ability): bool
    {
        return in_array($ability, $this->abilities(), true);
    }

    /**
     * @return list<StaffAbility>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::Owner => StaffAbility::cases(),
            self::Support => [StaffAbility::View, StaffAbility::SupportCustomers, StaffAbility::ManageRegistry],
            self::Finance => [StaffAbility::View, StaffAbility::RecordPayments, StaffAbility::Refund, StaffAbility::Freeze, StaffAbility::ManageOwnRenewals],
            self::ReadOnly => [StaffAbility::View],
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Support => 'Support',
            self::Finance => 'Finance',
            self::ReadOnly => 'Read-only',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Owner => 'primary',
            self::Support, self::Finance => 'info',
            self::ReadOnly => 'gray',
        };
    }
}
