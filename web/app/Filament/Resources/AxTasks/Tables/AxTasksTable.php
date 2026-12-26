<?php

namespace App\Filament\Resources\AxTasks\Tables;

use App\Enums\AxTaskStatus;
use App\Filament\Resources\AxTasks\Actions\AxTaskActions;
use App\Models\AxTask;
use App\Registry\Ax\AxTaskInstructions;
use Carbon\CarbonInterface;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AxTasksTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('Task')
                    ->sortable(),
                TextColumn::make('work')
                    ->label('What to do')
                    ->state(fn (AxTask $record): string => app(AxTaskInstructions::class)->title($record))
                    ->wrap(),
                TextColumn::make('registryOperation.domain.unicode_name')
                    ->label('Domain')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('assignee.name')
                    ->label('Who')
                    ->placeholder('-'),
                TextColumn::make('due_at')
                    ->label('Due')
                    ->dateTime()
                    ->sortable()
                    ->color(function (AxTask $record): ?string {
                        $due = $record->getAttribute('due_at');

                        return $record->isOpen() && $due instanceof CarbonInterface && $due->isPast() ? 'danger' : null;
                    }),
                TextColumn::make('completed_at')
                    ->dateTime()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(AxTaskStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
                AxTaskActions::take(),
            ]);
    }
}
