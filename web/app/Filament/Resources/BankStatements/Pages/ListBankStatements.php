<?php

namespace App\Filament\Resources\BankStatements\Pages;

use App\Filament\Resources\BankStatements\Actions\ImportBankStatement;
use App\Filament\Resources\BankStatements\BankStatementResource;
use Filament\Resources\Pages\ListRecords;

class ListBankStatements extends ListRecords
{
    protected static string $resource = BankStatementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportBankStatement::make(),
        ];
    }
}
