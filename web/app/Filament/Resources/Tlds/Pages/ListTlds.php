<?php

namespace App\Filament\Resources\Tlds\Pages;

use App\Filament\Resources\Tlds\Actions\ImportDynadotEndings;
use App\Filament\Resources\Tlds\TldResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTlds extends ListRecords
{
    protected static string $resource = TldResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportDynadotEndings::make(),
            CreateAction::make(),
        ];
    }
}
