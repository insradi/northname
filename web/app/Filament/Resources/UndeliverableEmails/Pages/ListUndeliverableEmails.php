<?php

namespace App\Filament\Resources\UndeliverableEmails\Pages;

use App\Filament\Resources\UndeliverableEmails\UndeliverableEmailResource;
use Filament\Resources\Pages\ListRecords;

class ListUndeliverableEmails extends ListRecords
{
    protected static string $resource = UndeliverableEmailResource::class;
}
