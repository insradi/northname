<?php

namespace App\Filament\Resources\CustomerNotices\Pages;

use App\Filament\Resources\CustomerNotices\CustomerNoticeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCustomerNotices extends ListRecords
{
    protected static string $resource = CustomerNoticeResource::class;

    public function getSubheading(): string
    {
        return 'What every customer has to know: a change of the terms, maintenance, an incident, a shop that closes down. docs/runbooks/continuity.md says when each is due.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Write a notice'),
        ];
    }
}
