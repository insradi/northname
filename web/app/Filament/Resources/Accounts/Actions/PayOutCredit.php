<?php

namespace App\Filament\Resources\Accounts\Actions;

use App\Billing\BonusCredit;
use App\Billing\InsufficientCredit;
use App\Billing\ManualRefunds;
use App\Filament\Resources\Payments\Actions\ManualRefundActions;
use App\Models\Account;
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
 * Paying account credit out to the customer's bank, when they ask for it (P36). The balance leaves the ledger as
 * soon as the payout is opened, so it can't be spent while the transfer is being made; staff then make the transfer
 * and mark it sent under Billing → Refunds.
 */
class PayOutCredit
{
    public static function make(): Action
    {
        return Action::make('payOutCredit')
            ->label(__('Pay out credit'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('danger')
            ->modalDescription(fn (Account $record): string => __('Can be paid out: :balance. The amount leaves the account now so it cannot be spent twice; make the transfer in the bank and mark it sent under Billing → Refunds.', [
                'balance' => LocaleFormat::money(app(BonusCredit::class)->payable($record), 'EUR', 'en'),
            ]).(app(BonusCredit::class)->left($record) === 0 ? '' : ' '.__('A bonus of :bonus for invitations stays: it is never paid out.', [
                'bonus' => LocaleFormat::money(app(BonusCredit::class)->left($record), 'EUR', 'en'),
            ])))
            ->schema([
                TextInput::make('amount')
                    ->label(__('Amount (€)'))
                    ->required()
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->default(fn (Account $record): string => number_format(app(BonusCredit::class)->payable($record) / 100, 2, '.', '')),
                ...ManualRefundActions::payoutFields(),
                Textarea::make('reason')->label(__('Note (shown to the customer)'))->required()->maxLength(200),
            ])
            ->visible(fn (Account $record): bool => app(BonusCredit::class)->payable($record) > 0)
            ->action(function (Account $record, array $data): void {
                /** @var array{amount?: mixed, reason?: mixed, payout_iban?: mixed, payout_name?: mixed} $data */
                try {
                    app(ManualRefunds::class)->withdrawCredit(
                        $record,
                        ManualRefundActions::cents($data['amount'] ?? null),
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

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
