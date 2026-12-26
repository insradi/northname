<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a backup run does (P04): back the server up, test that the off-site storage answers, or check that the latest
 * backup restores (its databases imported into scratch databases).
 */
enum BackupKind: string implements HasLabel
{
    case Backup = 'backup';
    case StorageTest = 'storage_test';
    case RestoreCheck = 'restore_check';

    public function getLabel(): string
    {
        return match ($this) {
            self::Backup => 'Backup',
            self::StorageTest => 'Storage test',
            self::RestoreCheck => 'Restore check',
        };
    }
}
