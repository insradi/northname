<?php

namespace App\Filament\Resources\OwnRenewals\Pages;

use App\Filament\Resources\OwnRenewals\OwnRenewalResource;
use App\OwnRenewals\OwnRenewals;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageOwnRenewals extends ManageRecords
{
    protected static string $resource = OwnRenewalResource::class;

    public function getTitle(): string
    {
        return 'Our renewals';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('detectOwnRenewals')
                ->label('Check now')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(function (): void {
                    $found = app(OwnRenewals::class)->detect();
                    Notification::make()->success()->title("Checked: {$found} found automatically.")->send();
                }),
            CreateAction::make()->label('Add a renewal'),
        ];
    }
}
