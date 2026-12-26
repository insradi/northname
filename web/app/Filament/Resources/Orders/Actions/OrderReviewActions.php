<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Checkout\OrderReview;
use App\Models\Order;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use LogicException;

/**
 * Deciding about an order fraud screening flagged (P47). Approving registers it exactly as it would have been;
 * rejecting cancels it and sends the money straight back. Both are audited, and only a rejection reaches the
 * customer.
 */
class OrderReviewActions
{
    public static function approve(): Action
    {
        return Action::make('approveOrder')
            ->label(__('Approve and register'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(fn (Order $record): string => __('The order goes ahead as normal. Scored :score: :signals', [
                'score' => $record->risk_score,
                'signals' => self::signals($record),
            ]))
            ->schema([
                Textarea::make('note')->label(__('Note (kept with the order)'))->maxLength(200),
            ])
            ->visible(fn (Order $record): bool => $record->awaitsReview())
            ->action(function (Order $record, array $data): void {
                /** @var array{note?: mixed} $data */
                try {
                    app(OrderReview::class)->approve($record, self::staff(), is_string($data['note'] ?? null) ? $data['note'] : '');
                } catch (LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Approved. Registration has started.'))->send();
            });
    }

    public static function reject(): Action
    {
        return Action::make('rejectOrder')
            ->label(__('Reject and refund'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalDescription(fn (Order $record): string => __('Nothing is registered and :amount goes back to the customer. Scored :score: :signals', [
                'amount' => LocaleFormat::money($record->total_cents, 'EUR', 'en'),
                'score' => $record->risk_score,
                'signals' => self::signals($record),
            ]))
            ->schema([
                Textarea::make('reason')
                    ->label(__('Why (kept with the order, not sent to the customer)'))
                    ->required()
                    ->maxLength(200),
                Radio::make('refund_to')
                    ->label(__('Send the money back'))
                    ->options([
                        'original' => __('To the payment method it came from, where the gateway can do it'),
                        'credit' => __('To the account’s credit'),
                    ])
                    ->default('original')
                    ->required(),
            ])
            ->visible(fn (Order $record): bool => $record->awaitsReview())
            ->action(function (Order $record, array $data): void {
                /** @var array{reason?: mixed, refund_to?: mixed} $data */
                try {
                    app(OrderReview::class)->reject(
                        $record,
                        self::staff(),
                        is_string($data['reason'] ?? null) ? $data['reason'] : '',
                        ($data['refund_to'] ?? 'original') === 'original',
                    );
                } catch (LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Rejected. The customer has been refunded and told.'))->send();
            });
    }

    private static function signals(Order $record): string
    {
        $details = array_column($record->risk_signals ?? [], 'detail');

        return $details === [] ? __('no signals recorded') : implode(' · ', $details);
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
