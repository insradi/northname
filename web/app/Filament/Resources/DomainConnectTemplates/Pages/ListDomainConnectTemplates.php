<?php

namespace App\Filament\Resources\DomainConnectTemplates\Pages;

use App\Filament\Resources\DomainConnectTemplates\Actions\DomainConnectTemplateActions;
use App\Filament\Resources\DomainConnectTemplates\DomainConnectTemplateResource;
use Filament\Resources\Pages\ListRecords;

class ListDomainConnectTemplates extends ListRecords
{
    protected static string $resource = DomainConnectTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DomainConnectTemplateActions::import(),
        ];
    }
}
