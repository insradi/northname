<?php

namespace App\Filament\Resources\RegistryOperations\Actions;

use App\Models\RegistryOperation;
use App\Models\User;
use App\Registry\Pipeline\OperationControl;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use LogicException;

/**
 * Retry, "done by hand" and cancel for operations that are waiting. Used on the list and on the operation page.
 */
class RegistryOperationActions
{
    public static function retry(): Action
    {
        return Action::make('retry')
            ->label(__('Retry now'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->requiresConfirmation()
            ->modalDescription(__('The operation runs again right away. If an earlier attempt may have reached the registry, the run checks the registry first and does not repeat the change.'))
            ->visible(fn (RegistryOperation $record): bool => app(OperationControl::class)->canRetry($record))
            ->action(function (RegistryOperation $record): void {
                try {
                    app(OperationControl::class)->retry($record, self::staff());
                } catch (LogicException) {
                    Notification::make()->danger()->title(__('This operation is no longer waiting.'))->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Retry started.'))->send();
            });
    }

    /**
     * For a change of holder made in the registry's own panel (P66): nothing we can read there would tell us.
     */
    public static function doneByHand(): Action
    {
        return Action::make('doneByHand')
            ->label(__('Done by hand'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(__('Say so only once the registry shows the new holder. The domain then gets that holder here too, and the customer sees it as done.'))
            ->visible(fn (RegistryOperation $record): bool => app(OperationControl::class)->canFinishByHand($record))
            ->action(function (RegistryOperation $record): void {
                try {
                    app(OperationControl::class)->finishByHand($record, self::staff());
                } catch (LogicException) {
                    Notification::make()->danger()->title(__('This operation is no longer waiting.'))->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Recorded as done.'))->send();
            });
    }

    public static function cancel(): Action
    {
        // Not "cancel": Filament names its own modal buttons that, so staff roles couldn't tell the two apart (P55).
        return Action::make('cancelOperation')
            ->label(__('Cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Cancelling stops the operation for good. If it belongs to an order, the item is marked failed and refunded to account credit. If an earlier attempt may have reached the registry, check the domain there first.'))
            ->schema([
                Textarea::make('reason')
                    ->label(__('Reason'))
                    ->required()
                    ->maxLength(500),
            ])
            ->visible(fn (RegistryOperation $record): bool => app(OperationControl::class)->canCancel($record))
            ->action(function (RegistryOperation $record, array $data): void {
                /** @var array<string, mixed> $data */
                $reason = $data['reason'] ?? '';

                try {
                    app(OperationControl::class)->cancel($record, self::staff(), is_string($reason) ? $reason : '');
                } catch (LogicException) {
                    Notification::make()->danger()->title(__('This operation is no longer waiting.'))->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Operation cancelled.'))->send();
            });
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
