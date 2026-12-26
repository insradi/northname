<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\Actions\ManualRefundActions;
use App\Filament\Resources\Payments\Actions\RefundToPaymentMethod;
use App\Filament\Resources\Payments\PaymentResource;
use Filament\Resources\Pages\ViewRecord;

class ViewPayment extends ViewRecord
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RefundToPaymentMethod::make(),
            ManualRefundActions::toCredit(),
            ManualRefundActions::byBankTransfer(),
        ];
    }
}
