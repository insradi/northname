<?php

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Models\PromoCode;
use Filament\Resources\Pages\CreateRecord;

class CreatePromoCode extends CreateRecord
{
    protected static string $resource = PromoCodeResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return PromoCodeResource::tidy($data);
    }

    protected function afterCreate(): void
    {
        $code = $this->getRecord();

        if ($code instanceof PromoCode) {
            PromoCodeResource::warnOfLosses($code);
        }
    }
}
