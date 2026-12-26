<?php

namespace App\Filament\Resources\RegistryOperations\Pages;

use App\Filament\Resources\RegistryOperations\Actions\RegistryOperationActions;
use App\Filament\Resources\RegistryOperations\RegistryOperationResource;
use Filament\Resources\Pages\ViewRecord;

class ViewRegistryOperation extends ViewRecord
{
    protected static string $resource = RegistryOperationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RegistryOperationActions::retry(),
            RegistryOperationActions::doneByHand(),
            RegistryOperationActions::cancel(),
        ];
    }
}
