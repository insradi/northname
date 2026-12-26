<?php

namespace App\Filament\Resources\CustomerNotices\Pages;

use App\Filament\Resources\CustomerNotices\CustomerNoticeResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateCustomerNotice extends CreateRecord
{
    protected static string $resource = CustomerNoticeResource::class;

    protected static bool $canCreateAnother = false;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return CustomerNoticeResource::tidy($data) + ['written_by' => Filament::auth()->id()];
    }

    /**
     * To the page that shows it as customers will read it, and what is still missing.
     */
    protected function getRedirectUrl(): string
    {
        return CustomerNoticeResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
