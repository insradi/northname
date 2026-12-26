<?php

namespace App\Filament\Resources\TldCosts\Pages;

use App\Filament\Resources\TldCosts\TldCostResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTldCosts extends ListRecords
{
    protected static string $resource = TldCostResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
