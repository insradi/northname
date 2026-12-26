<?php

namespace App\Filament\Resources\RegistryOperations\Tables;

use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Filament\Resources\RegistryOperations\Actions\RegistryOperationActions;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class RegistryOperationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('uuid')
                    ->label('Operation')
                    ->limit(8)
                    ->searchable(),
                TextColumn::make('domain.unicode_name')
                    ->label('Domain')
                    ->searchable(),
                TextColumn::make('backend')
                    ->badge(),
                TextColumn::make('type')
                    ->badge(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('attempts')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('error_code')
                    ->placeholder('-'),
                TextColumn::make('available_at')
                    ->label('Next retry')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('finished_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(RegistryOperationStatus::class),
                SelectFilter::make('backend')
                    ->options(RegistryBackend::class),
            ])
            ->recordActions([
                ViewAction::make(),
                RegistryOperationActions::retry(),
                RegistryOperationActions::doneByHand(),
                RegistryOperationActions::cancel(),
            ]);
    }
}
