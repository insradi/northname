<?php

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Models\PromoCode;
use Filament\Resources\Pages\EditRecord;

class EditPromoCode extends EditRecord
{
    protected static string $resource = PromoCodeResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return PromoCodeResource::tidy($data);
    }

    protected function afterSave(): void
    {
        $code = $this->getRecord();

        if ($code instanceof PromoCode) {
            PromoCodeResource::warnOfLosses($code);
        }
    }
}
