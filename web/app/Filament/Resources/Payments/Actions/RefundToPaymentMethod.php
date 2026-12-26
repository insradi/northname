<?php

namespace App\Filament\Resources\Payments\Actions;

use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use App\Payments\BtcPay\BtcPayError;
use App\Payments\BtcPay\BtcPayRefunds;
use App\Payments\Contracts\RefundsToOriginalMethod;
use App\Payments\PayPal\PayPalError;
use App\Payments\PayPal\PayPalRefunds;
use App\Support\Localization\LocaleFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use LogicException;

/**
 * Sends money back to where it came from (P32 PayPal, P33 BTCPay). Audited; the customer is emailed. Nothing happens
 * to the order or its domains: cancelling those is a separate decision.
 */
class RefundToPaymentMethod
{
    public static function make(): Action
    {
        return Action::make('refundToPaymentMethod')
            ->label(fn (Payment $record): string => $record->gateway === PaymentGateway::Btcpay ? 'Refund in bitcoin (BTCPay)' : 'Refund through PayPal')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (Payment $record): string => sprintf(
                'Up to %s can still be refunded. %s The order and its domains are not changed.',
                LocaleFormat::money(self::service($record)?->refundableCents($record) ?? 0, 'EUR', 'en'),
                $record->gateway === PaymentGateway::Btcpay
                    ? 'BTCPay creates a pull payment: the customer gets a link to claim it to their own wallet, and you approve the payout in BTCPay.'
                    : 'The money goes back to the payer’s PayPal account.',
            ))
            ->schema([
                TextInput::make('amount')
                    ->label('Amount to refund (€)')
                    ->required()
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->default(fn (Payment $record): string => number_format((self::service($record)?->refundableCents($record) ?? 0) / 100, 2, '.', '')),
                Textarea::make('reason')
                    ->label('Reason (shown to the customer)')
                    ->required()
                    ->maxLength(200),
            ])
            ->visible(function (Payment $record): bool {
                $service = self::service($record);

                return $service !== null
                    && in_array($record->status, [PaymentStatus::Completed, PaymentStatus::PartiallyRefunded], true)
                    && $service->refundableCents($record) > 0;
            })
            ->action(function (Payment $record, array $data): void {
                /** @var array{amount?: mixed, reason?: mixed} $data */
                $cents = (int) round((float) ($data['amount'] ?? 0) * 100);
                $reason = is_string($data['reason'] ?? null) ? $data['reason'] : '';
                $service = self::service($record);

                if ($service === null) {
                    return;
                }

                try {
                    $refund = $service->refund($record, $cents, $reason, self::staff());
                } catch (LogicException|PayPalError|BtcPayError $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(sprintf('Refund %s.', $refund->status->value))->send();
            });
    }

    private static function service(Payment $payment): ?RefundsToOriginalMethod
    {
        return match ($payment->gateway) {
            PaymentGateway::PayPal => app(PayPalRefunds::class),
            PaymentGateway::Btcpay => app(BtcPayRefunds::class),
            default => null,
        };
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
