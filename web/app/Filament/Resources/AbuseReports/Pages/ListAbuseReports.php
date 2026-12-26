<?php

namespace App\Filament\Resources\AbuseReports\Pages;

use App\Filament\Resources\AbuseReports\AbuseReportResource;
use App\Filament\Resources\AbuseReports\Actions\AbuseReportActions;
use Filament\Resources\Pages\ListRecords;

class ListAbuseReports extends ListRecords
{
    protected static string $resource = AbuseReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AbuseReportActions::add(),
        ];
    }
}
