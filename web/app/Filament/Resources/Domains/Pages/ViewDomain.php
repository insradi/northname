<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Resources\Domains\Actions\HideHolder;
use App\Filament\Resources\Domains\Actions\HolderCorrection;
use App\Filament\Resources\Domains\DomainResource;
use Filament\Resources\Pages\ViewRecord;

class ViewDomain extends ViewRecord
{
    protected static string $resource = DomainResource::class;

    protected function getHeaderActions(): array
    {
        return [
            HolderCorrection::make(),
            HideHolder::make(),
        ];
    }
}
