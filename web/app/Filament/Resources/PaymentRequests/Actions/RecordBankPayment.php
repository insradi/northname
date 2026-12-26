<?php

namespace App\Filament\Resources\PaymentRequests\Actions;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Payments\PaymentSettlement;
use App\Payments\Settlement;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Staff record a bank transfer that arrived on the account (P31), until the bank statement import (P36) does it.
 * PaymentSettlement decides what the money does: pays the order, stays short (partial), or goes to credit.
 */
class RecordBankPayment
{
    public static function make(): Action
    {
        return Action::make('recordBankPayment')
            ->label(__('Record bank payment'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalDescription(fn (PaymentRequest $record): string => $record->status === PaymentRequestStatus::Open
                ? __('Still due: :due. The full amount pays the order and starts registration; less keeps it waiting; more goes to the customer’s credit.', [
                    'due' => LocaleFormat::money(app(PaymentSettlement::class)->remainingCents($record), 'EUR', 'en'),
                ])
                : __('This request is no longer open, so the whole amount goes to the customer’s account credit.'))
            ->schema([
                TextInput::make('amount')
                    ->label(__('Amount received (€)'))
                    ->required()
                    ->numeric()
                    ->minValue(0.01)
                    ->maxValue(100000)
                    ->step(0.01),
                DatePicker::make('received_on')
                    ->label(__('Date on the bank statement'))
                    ->required()
                    ->default(now())
                    ->maxDate(now()),
                TextInput::make('bank_reference')
                    ->label(__('Bank archive ID of the payment'))
                    ->helperText(__('The unique ID the bank gives the transaction (arkistointitunnus). The same ID can’t be recorded twice.'))
                    ->required()
                    ->maxLength(120),
            ])
            ->visible(fn (PaymentRequest $record): bool => $record->gateway === PaymentGateway::BankTransfer)
            ->action(function (PaymentRequest $record, array $data): void {
                /** @var array{amount?: mixed, received_on?: mixed, bank_reference?: mixed} $data */
                $cents = (int) round((float) ($data['amount'] ?? 0) * 100);
                $receivedOn = is_string($data['received_on'] ?? null) ? CarbonImmutable::parse($data['received_on']) : null;
                $reference = trim(is_string($data['bank_reference'] ?? null) ? $data['bank_reference'] : '');

                $settlement = app(PaymentSettlement::class)->receive($record, $cents, $reference, $receivedOn, [], self::staff());
                $record->refresh();

                $notification = match ($settlement->outcome) {
                    Settlement::PAID => Notification::make()->success()->title(__('Paid. Registration has started.')),
                    Settlement::PARTIAL => Notification::make()->warning()->title(__('Recorded. :due is still due.', ['due' => LocaleFormat::money($settlement->remainingCents, 'EUR', 'en')])),
                    Settlement::CREDITED => Notification::make()->warning()->title(__('Recorded and added to the customer’s account credit.')),
                    default => Notification::make()->danger()->title(__('This bank archive ID was recorded before. Nothing changed.')),
                };

                $notification->send();
            });
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
