<?php

namespace App\Filament\Resources\CustomerNotices\Pages;

use App\Filament\Resources\CustomerNotices\CustomerNoticeResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCustomerNotice extends EditRecord
{
    protected static string $resource = CustomerNoticeResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return CustomerNoticeResource::tidy($data);
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return CustomerNoticeResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * Who has it is on the page that shows it.
     */
    public function getRelationManagers(): array
    {
        return [];
    }
}
