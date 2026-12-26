<?php

namespace App\Filament\Resources\Payments\Actions;

use App\Billing\InsufficientCredit;
use App\Billing\ManualRefunds;
use App\Enums\PaymentStatus;
use App\Models\Payment;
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
 * The refunds staff make themselves (P36): back to account credit, or by bank transfer.
 *
 * **A registered domain is not refundable** — it has already been paid for at the registry. These are for failed
 * registrations, overpayments and goodwill, and the order and its domains are never changed by a refund.
 */
class ManualRefundActions
{
    public static function toCredit(): Action
    {
        return Action::make('refundToCredit')
            ->label(__('Refund to account credit'))
            ->icon(Heroicon::OutlinedWallet)
            ->requiresConfirmation()
            ->modalDescription(fn (Payment $record): string => __('Up to :amount can still be given back. The credit is in the account at once, and the customer can spend it or ask for it to be paid out. Domains already registered are not refundable and are not changed.', [
                'amount' => LocaleFormat::money(app(ManualRefunds::class)->refundableCents($record), 'EUR', 'en'),
            ]))
            ->schema([
                self::amount(),
                Textarea::make('reason')->label(__('Reason (shown to the customer)'))->required()->maxLength(200),
            ])
            ->visible(fn (Payment $record): bool => self::refundable($record) && app(ManualRefunds::class)->canGoToCredit($record))
            ->action(function (Payment $record, array $data): void {
                /** @var array{amount?: mixed, reason?: mixed} $data */
                try {
                    app(ManualRefunds::class)->toCredit(
                        $record,
                        self::cents($data['amount'] ?? null),
                        is_string($data['reason'] ?? null) ? $data['reason'] : '',
                        self::staff(),
                    );
                } catch (LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Refunded to account credit.'))->send();
            });
    }

    public static function byBankTransfer(): Action
    {
        return Action::make('refundByBankTransfer')
            ->label(__('Refund by bank transfer'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('danger')
            ->modalDescription(fn (Payment $record): string => __('Up to :amount can still be given back. This only writes down what to pay: make the transfer in the bank, then mark it sent under Billing → Refunds.', [
                'amount' => LocaleFormat::money(app(ManualRefunds::class)->refundableCents($record), 'EUR', 'en'),
            ]))
            ->schema([
                self::amount(),
                ...self::payoutFields(),
                Textarea::make('reason')->label(__('Reason (shown to the customer)'))->required()->maxLength(200),
            ])
            ->visible(fn (Payment $record): bool => self::refundable($record) && app(ManualRefunds::class)->canGoToBank($record))
            ->action(function (Payment $record, array $data): void {
                /** @var array{amount?: mixed, reason?: mixed, payout_iban?: mixed, payout_name?: mixed} $data */
                try {
                    app(ManualRefunds::class)->byBankTransfer(
                        $record,
                        self::cents($data['amount'] ?? null),
                        is_string($data['reason'] ?? null) ? $data['reason'] : '',
                        is_string($data['payout_iban'] ?? null) ? $data['payout_iban'] : '',
                        is_string($data['payout_name'] ?? null) ? $data['payout_name'] : '',
                        self::staff(),
                    );
                } catch (LogicException|InsufficientCredit $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Waiting to be paid. Make the transfer, then mark it sent.'))->send();
            });
    }

    /**
     * @return list<TextInput>
     */
    public static function payoutFields(): array
    {
        return [
            TextInput::make('payout_iban')
                ->label(__('IBAN to pay'))
                ->required()
                ->maxLength(40)
                ->rule(fn (): callable => function (string $attribute, mixed $value, callable $fail): void {
                    if (! is_string($value) || ! ManualRefunds::looksLikeIban($value)) {
                        $fail(__('That does not look like an IBAN.'));
                    }
                }),
            TextInput::make('payout_name')->label(__('Account holder'))->required()->maxLength(120),
        ];
    }

    public static function amount(): TextInput
    {
        return TextInput::make('amount')
            ->label(__('Amount (€)'))
            ->required()
            ->numeric()
            ->minValue(0.01)
            ->step(0.01)
            ->default(fn (Payment $record): string => number_format(app(ManualRefunds::class)->refundableCents($record) / 100, 2, '.', ''));
    }

    public static function cents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function refundable(Payment $payment): bool
    {
        return $payment->status !== PaymentStatus::Reversed
            && app(ManualRefunds::class)->refundableCents($payment) > 0;
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
