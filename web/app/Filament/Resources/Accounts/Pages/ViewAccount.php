<?php

namespace App\Filament\Resources\Accounts\Pages;

use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Accounts\Actions\AccountFreezeActions;
use App\Filament\Resources\Accounts\Actions\PayOutCredit;
use App\Filament\Resources\Accounts\Actions\StopApiAccess;
use Filament\Resources\Pages\ViewRecord;

class ViewAccount extends ViewRecord
{
    protected static string $resource = AccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PayOutCredit::make(),
            StopApiAccess::revokeToken(),
            StopApiAccess::removeWebhook(),
            AccountFreezeActions::freeze(),
            AccountFreezeActions::lift(),
        ];
    }
}
