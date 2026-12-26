<?php

namespace App\Filament\Resources\Refunds\Pages;

use App\Filament\Resources\Refunds\Actions\ManualPayoutActions;
use App\Filament\Resources\Refunds\RefundResource;
use Filament\Resources\Pages\ViewRecord;

class ViewRefund extends ViewRecord
{
    protected static string $resource = RefundResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ManualPayoutActions::markSent(),
            ManualPayoutActions::cancel(),
        ];
    }
}
