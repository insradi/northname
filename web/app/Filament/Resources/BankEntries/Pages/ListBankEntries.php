<?php

namespace App\Filament\Resources\BankEntries\Pages;

use App\Filament\Resources\BankEntries\BankEntryResource;
use Filament\Resources\Pages\ListRecords;

class ListBankEntries extends ListRecords
{
    protected static string $resource = BankEntryResource::class;
}
