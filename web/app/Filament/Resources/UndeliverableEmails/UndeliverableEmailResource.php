<?php

namespace App\Filament\Resources\UndeliverableEmails;

use App\Filament\Resources\UndeliverableEmails\Pages\ListUndeliverableEmails;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Support\Audit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Addresses our email can't reach (P44): a permanent bounce, or the recipient marked it as spam. Staff ask the customer
 * for a working address, then clear the entry. The account page flags the same members.
 */
class UndeliverableEmailResource extends Resource
{
    protected static ?string $model = UndeliverableEmail::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?string $slug = 'undeliverable-addresses';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return __('Email');
    }

    public static function getNavigationLabel(): string
    {
        return __('Undeliverable addresses');
    }

    public static function getModelLabel(): string
    {
        return __('undeliverable address');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Undeliverable addresses');
    }

    public static function getNavigationBadge(): ?string
    {
        $open = UndeliverableEmail::query()->whereNull('cleared_at')->count();

        return $open === 0 ? null : (string) $open;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('address')->searchable(),
                TextColumn::make('reason')->badge()->color('danger'),
                TextColumn::make('customer')
                    ->label('Signs in as')
                    ->state(fn (UndeliverableEmail $record): string => (string) (User::query()->where('email', $record->address)->value('name') ?? 'Nobody'))
                    ->toggleable(),
                TextColumn::make('detail')->placeholder('-')->wrap(),
                TextColumn::make('first_seen_at')->label('First')->dateTime()->sortable(),
                TextColumn::make('last_seen_at')->label('Last')->since()->sortable(),
                TextColumn::make('cleared_at')->label('Cleared')->dateTime()->placeholder('Open')->toggleable(),
            ])
            ->defaultSort('last_seen_at', 'desc')
            ->filters([
                TernaryFilter::make('open')
                    ->label('Open')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('cleared_at'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('cleared_at'),
                    ),
            ])
            ->recordActions([
                Action::make('clearUndeliverable')
                    ->label(__('Clear'))
                    ->icon(Heroicon::OutlinedCheck)
                    ->requiresConfirmation()
                    ->modalDescription('Once the customer has a working address again. If our email to this address fails again, it comes back here.')
                    ->visible(fn (UndeliverableEmail $record): bool => $record->isOpen())
                    ->action(function (UndeliverableEmail $record): void {
                        $staff = Filament::auth()->user();
                        abort_unless($staff instanceof User && $staff->is_staff, 403);

                        $record->update(['cleared_at' => now(), 'cleared_by' => $staff->id]);
                        Audit::record('mail.undeliverable_cleared', $staff, ['address' => $record->address]);
                        Notification::make()->success()->title(__('Cleared.'))->send();
                    }),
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
            'index' => ListUndeliverableEmails::route('/'),
        ];
    }
}
