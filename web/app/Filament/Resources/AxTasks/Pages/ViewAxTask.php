<?php

namespace App\Filament\Resources\AxTasks\Pages;

use App\Filament\Resources\AxTasks\Actions\AxTaskActions;
use App\Filament\Resources\AxTasks\AxTaskResource;
use Filament\Resources\Pages\ViewRecord;

class ViewAxTask extends ViewRecord
{
    protected static string $resource = AxTaskResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AxTaskActions::take(),
            AxTaskActions::showAuthCode(),
            AxTaskActions::done(),
            AxTaskActions::failed(),
        ];
    }
}
