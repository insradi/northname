<?php

namespace App\Filament\Resources\AbuseReports\Pages;

use App\Filament\Resources\AbuseReports\RestrictedAbuseReportResource;

class ListRestrictedAbuseReports extends ListAbuseReports
{
    protected static string $resource = RestrictedAbuseReportResource::class;
}
