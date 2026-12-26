<?php

namespace App\Filament\Resources\Accounts\Actions;

use App\Billing\AccountFreeze;
use App\Models\Account;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Freezing an account by hand (a dispute staff want to be safe about) and lifting a freeze once it is settled. Both
 * audited. A chargeback freezes the account on its own (PayPalWebhooks).
 */
class AccountFreezeActions
{
    public static function freeze(): Action
    {
        return Action::make('freeze')
            ->label(__('Freeze'))
            ->icon(Heroicon::OutlinedLockClosed)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('The account’s domains are locked at the registry, and nobody can unlock them or get a transfer key until the freeze is lifted.'))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(250),
            ])
            ->visible(fn (Account $record): bool => ! $record->isFrozen())
            ->action(function (Account $record, array $data): void {
                /** @var array{reason?: mixed} $data */
                app(AccountFreeze::class)->freeze($record, is_string($data['reason'] ?? null) ? $data['reason'] : '', self::staff());
                $record->refresh();
                Notification::make()->success()->title(__('Account frozen.'))->send();
            });
    }

    public static function lift(): Action
    {
        return Action::make('lift')
            ->label(__('Lift freeze'))
            ->icon(Heroicon::OutlinedLockOpen)
            ->requiresConfirmation()
            ->modalDescription(__('The domains stay locked at the registry; the customer can unlock them again. Lift the freeze only once the dispute or chargeback is settled.'))
            ->schema([
                Textarea::make('note')->label(__('How it was settled'))->required()->maxLength(250),
            ])
            ->visible(fn (Account $record): bool => $record->isFrozen())
            ->action(function (Account $record, array $data): void {
                /** @var array{note?: mixed} $data */
                app(AccountFreeze::class)->lift($record, self::staff(), is_string($data['note'] ?? null) ? $data['note'] : '');
                $record->refresh();
                Notification::make()->success()->title(__('Freeze lifted.'))->send();
            });
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
