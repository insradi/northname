<?php

namespace App\Filament\Resources\AccountRecoveries\Pages;

use App\Filament\Resources\AccountRecoveries\AccountRecoveryResource;
use App\Filament\Resources\AccountRecoveries\Actions\AccountRecoveryActions;
use Filament\Resources\Pages\ViewRecord;

class ViewAccountRecovery extends ViewRecord
{
    protected static string $resource = AccountRecoveryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AccountRecoveryActions::complete(),
            AccountRecoveryActions::cancel(),
        ];
    }
}
