<?php

namespace App\Filament\Resources\Refunds\Actions;

use App\Billing\ManualRefunds;
use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use LogicException;

/**
 * Closing a refund staff pay out themselves (P36): confirming the bank transfer was made, or cancelling one that
 * never will be. A cancelled withdrawal puts the credit back on the account.
 */
class ManualPayoutActions
{
    public static function markSent(): Action
    {
        return Action::make('markSent')
            ->label(__('Mark as sent'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(fn (Refund $record): string => __('Confirm that :amount was transferred to :iban. The customer is emailed, and a credit note is written where one belongs.', [
                'amount' => LocaleFormat::money($record->amount_cents, 'EUR', 'en'),
                'iban' => (string) $record->payout_iban,
            ]))
            ->schema([
                TextInput::make('bank_reference')
                    ->label(__('Bank archive ID of the transfer'))
                    ->helperText(__('Optional, but it is what ties this refund to the bank statement later.'))
                    ->maxLength(120),
            ])
            ->visible(fn (Refund $record): bool => self::waiting($record))
            ->action(function (Refund $record, array $data): void {
                /** @var array{bank_reference?: mixed} $data */
                $reference = is_string($data['bank_reference'] ?? null) && $data['bank_reference'] !== '' ? $data['bank_reference'] : null;

                try {
                    app(ManualRefunds::class)->markSent($record, self::staff(), $reference);
                } catch (LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Marked as sent. The customer has been told.'))->send();
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancelRefund')
            ->label(__('Cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Use this when the transfer will not be made. Credit that was set aside for a withdrawal goes back to the account.'))
            ->schema([
                Textarea::make('reason')->label(__('Why'))->required()->maxLength(200),
            ])
            ->visible(fn (Refund $record): bool => self::waiting($record))
            ->action(function (Refund $record, array $data): void {
                /** @var array{reason?: mixed} $data */
                try {
                    app(ManualRefunds::class)->cancel($record, self::staff(), is_string($data['reason'] ?? null) ? $data['reason'] : '');
                } catch (LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Cancelled.'))->send();
            });
    }

    private static function waiting(Refund $refund): bool
    {
        return $refund->method->isManual() && $refund->status === RefundStatus::Pending;
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
