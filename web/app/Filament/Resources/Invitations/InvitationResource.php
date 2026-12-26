<?php

namespace App\Filament\Resources\Invitations;

use App\Enums\InvitationStatus;
use App\Filament\Resources\Invitations\Actions\InvitationActions;
use App\Filament\Resources\Invitations\Pages\ListInvitations;
use App\Models\Invitation;
use App\Models\Order;
use App\Support\Localization\LocaleFormat;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Accounts that were opened through another customer's link (P71), and what became of the credit for it. Most settle themselves
 * (App\Invitations\InvitationRewards); where it isn't certain that two people are behind it, staff decide here.
 */
class InvitationResource extends Resource
{
    protected static ?string $model = Invitation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?string $navigationLabel = 'Invitations';

    protected static ?int $navigationSort = 12;

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = Invitation::query()->where('status', InvitationStatus::Review->value)->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['inviter', 'invited', 'order']))
            ->columns([
                TextColumn::make('created_at')->label('Account opened')->dateTime()->sortable(),
                TextColumn::make('inviter.name')->label('Invited by')->searchable(),
                TextColumn::make('invited.name')->label('New customer')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('detail')->label('Why')->wrap()->placeholder('–'),
                TextColumn::make('order')
                    ->state(fn (Invitation $record): ?string => $record->order === null ? null : Order::numberFrom((string) $record->order->uuid))
                    ->placeholder('–'),
                TextColumn::make('credit')
                    ->label('Credit: inviter, new')
                    ->state(fn (Invitation $record): string => LocaleFormat::money($record->inviter_cents, 'EUR', 'en').', '.LocaleFormat::money($record->invited_cents, 'EUR', 'en')),
                TextColumn::make('settled_at')->label('Settled')->dateTime()->sortable()->placeholder('–'),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options(InvitationStatus::class),
            ])
            ->recordActions([
                InvitationActions::give(),
                InvitationActions::refuse(),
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
            'index' => ListInvitations::route('/'),
        ];
    }
}
