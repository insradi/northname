<?php

namespace App\Filament\Resources\CustomerNotices\Pages;

use App\Filament\Resources\CustomerNotices\Actions\NoticeActions;
use App\Filament\Resources\CustomerNotices\CustomerNoticeResource;
use App\Models\CustomerNotice;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewCustomerNotice extends ViewRecord
{
    protected static string $resource = CustomerNoticeResource::class;

    public function getTitle(): string
    {
        $record = $this->getRecord();

        return $record instanceof CustomerNotice ? $record->title() : 'Notice';
    }

    protected function getHeaderActions(): array
    {
        return [
            NoticeActions::send(),
            NoticeActions::copyForMe(),
            EditAction::make(),
            NoticeActions::stop(),
            NoticeActions::goOn(),
            NoticeActions::site(),
        ];
    }

    /**
     * Nobody has a draft.
     */
    public function getRelationManagers(): array
    {
        $record = $this->getRecord();

        return $record instanceof CustomerNotice && $record->isDraft() ? [] : parent::getRelationManagers();
    }
}
