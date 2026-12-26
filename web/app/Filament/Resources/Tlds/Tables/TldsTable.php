<?php

namespace App\Filament\Resources\Tlds\Tables;

use App\Models\Tld;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TldsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Ending')
                    ->formatStateUsing(fn (string $state): string => '.'.$state)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('backend')
                    ->badge(),
                IconColumn::make('is_active')
                    ->label('Sold')
                    ->boolean(),
                IconColumn::make('new_registrations')
                    ->label('New names')
                    ->boolean(),
                TextColumn::make('allowed_years')
                    ->label('Periods')
                    ->formatStateUsing(fn (mixed $state): string => is_array($state) ? implode(', ', $state) : (string) $state),
                IconColumn::make('supports_idn')
                    ->label('IDN')
                    ->boolean(),
                IconColumn::make('supports_dnssec')
                    ->label('DNSSEC')
                    ->boolean(),
                // From Dynadot's price list, every night (P67). Empty where the registry has rules of its own.
                IconColumn::make('supports_privacy')
                    ->label('WHOIS privacy')
                    ->boolean(),
                TextColumn::make('costs_count')
                    ->label('Costs')
                    ->counts('costs'),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
            ])
            ->recordUrl(fn (Tld $record): string => TldsTable::editUrl($record));
    }

    private static function editUrl(Tld $record): string
    {
        return route('filament.admin.resources.tlds.edit', ['record' => $record]);
    }
}
