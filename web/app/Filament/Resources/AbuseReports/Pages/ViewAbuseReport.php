<?php

namespace App\Filament\Resources\AbuseReports\Pages;

use App\Filament\Resources\AbuseReports\AbuseReportResource;
use App\Filament\Resources\AbuseReports\Actions\AbuseReportActions;
use Filament\Resources\Pages\ViewRecord;

class ViewAbuseReport extends ViewRecord
{
    protected static string $resource = AbuseReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AbuseReportActions::take(),
            AbuseReportActions::notifyHolder(),
            AbuseReportActions::suspend(),
            AbuseReportActions::lift(),
            AbuseReportActions::recordHotline(),
            AbuseReportActions::close(),
        ];
    }
}
