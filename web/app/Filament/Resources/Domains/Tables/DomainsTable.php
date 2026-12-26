<?php

namespace App\Filament\Resources\Domains\Tables;

use App\Enums\DomainStatus;
use App\Enums\HealthSeverity;
use App\Enums\RegistryBackend;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DomainsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('unicode_name')
                    ->label('Domain')
                    ->searchable(['name', 'unicode_name']),
                TextColumn::make('account.name')
                    ->searchable(),
                TextColumn::make('tld.backend')
                    ->label('Registry')
                    ->badge(),
                TextColumn::make('status')
                    ->badge(),
                // The latest health check (P64), so staff see which domains have a problem (P45).
                TextColumn::make('healthCheck.status')
                    ->label('Health')
                    ->badge()
                    ->placeholder('Not checked yet'),
                TextColumn::make('expires_at')
                    ->dateTime()
                    ->sortable(),
                IconColumn::make('auto_renew')
                    ->boolean(),
                IconColumn::make('transfer_lock')
                    ->boolean(),
                TextColumn::make('healthCheck.checked_at')
                    ->label('Health checked')
                    ->since()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_synced_at')
                    ->label('Last compared')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(DomainStatus::class),
                SelectFilter::make('registry')
                    ->label('Registry')
                    ->options(RegistryBackend::class)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('tld', fn (Builder $tld): Builder => $tld->where('backend', $data['value']))),
                SelectFilter::make('health')
                    ->label('Health')
                    ->options(HealthSeverity::class)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('healthCheck', fn (Builder $check): Builder => $check->where('status', $data['value']))),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
