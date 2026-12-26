<?php

namespace App\Filament\Resources\MailLogs;

use App\Enums\MailStatus;
use App\Filament\Resources\MailLogs\Pages\ListMailLogs;
use App\Models\MailLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Every email Northname sent, held or couldn't send (P44), and what the provider said afterwards. Read-only: who it
 * went to, the subject and the template, never the body.
 */
class MailLogResource extends Resource
{
    protected static ?string $model = MailLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static ?string $slug = 'mail-log';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return __('Email');
    }

    public static function getNavigationLabel(): string
    {
        return __('Mail log');
    }

    public static function getModelLabel(): string
    {
        return __('email');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Mail log');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime()->sortable(),
                TextColumn::make('recipient')->label('To')->searchable()->wrap(),
                TextColumn::make('subject')->searchable()->wrap(),
                TextColumn::make('notification')->label('Template')->state(fn (MailLog $record): string => $record->template())->toggleable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('locale')->label('Language')->placeholder('-')->toggleable(),
                TextColumn::make('mailer')->label('Through')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('message_id')->label('Message ID')->placeholder('-')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('feedback')->label('Provider said')->placeholder('-')->wrap()->toggleable(),
                TextColumn::make('error')->placeholder('-')->wrap()->toggleable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(MailStatus::class),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMailLogs::route('/'),
        ];
    }
}
