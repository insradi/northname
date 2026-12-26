<?php

namespace App\Filament\Resources\BankEntries\Actions;

use App\Enums\BankEntryStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Models\BankStatementEntry;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Payments\Bank\BankImport;
use App\Payments\PaymentSettlement;
use App\Support\Localization\LocaleFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use LogicException;

/**
 * What staff do with a bank line nobody could place (P36): point it at the payment request it belongs to, or set it
 * aside as nothing to do with a customer. Both are audited.
 */
class BankEntryActions
{
    public static function assign(): Action
    {
        return Action::make('assignBankEntry')
            ->label(__('Assign to a payment request'))
            ->icon(Heroicon::OutlinedLink)
            ->modalDescription(fn (BankStatementEntry $record): string => __('The full :amount is recorded against the request you choose, exactly as if it had carried the right reference.', [
                'amount' => LocaleFormat::money($record->amount_cents, 'EUR', 'en'),
            ]))
            ->schema([
                Select::make('payment_request_id')
                    ->label(__('Payment request'))
                    ->required()
                    ->searchable()
                    ->options(fn (): array => self::openRequests()),
            ])
            ->visible(fn (BankStatementEntry $record): bool => $record->status === BankEntryStatus::Unmatched && $record->amount_cents > 0)
            ->action(function (BankStatementEntry $record, array $data): void {
                /** @var array{payment_request_id?: mixed} $data */
                $request = PaymentRequest::query()->find($data['payment_request_id'] ?? null);

                if (! $request instanceof PaymentRequest) {
                    Notification::make()->danger()->title(__('That payment request no longer exists.'))->send();

                    return;
                }

                try {
                    $status = app(BankImport::class)->assign($record, $request, self::staff());
                } catch (InvalidArgumentException|LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();

                Notification::make()
                    ->success()
                    ->title(match ($status) {
                        BankEntryStatus::Credited => __('Recorded and added to the customer’s account credit.'),
                        BankEntryStatus::Duplicate => __('This bank line was already recorded. Nothing changed.'),
                        default => __('Recorded against the payment request.'),
                    })
                    ->send();
            });
    }

    public static function ignore(): Action
    {
        return Action::make('ignoreBankEntry')
            ->label(__('Set aside'))
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('gray')
            ->modalDescription(__('For interest, bank charges and transfers of your own: the line is kept for the record but never becomes a customer payment.'))
            ->schema([
                Textarea::make('note')->label(__('What it is'))->required()->maxLength(200),
            ])
            ->visible(fn (BankStatementEntry $record): bool => $record->status === BankEntryStatus::Unmatched)
            ->action(function (BankStatementEntry $record, array $data): void {
                /** @var array{note?: mixed} $data */
                try {
                    app(BankImport::class)->ignore($record, self::staff(), is_string($data['note'] ?? null) ? $data['note'] : '');
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Set aside.'))->send();
            });
    }

    /**
     * Open bank-transfer requests, newest first, labelled so staff can recognise the one they mean.
     *
     * @return array<int, string>
     */
    private static function openRequests(): array
    {
        $settlement = app(PaymentSettlement::class);

        return PaymentRequest::query()
            ->with('account')
            ->where('gateway', PaymentGateway::BankTransfer->value)
            ->where('status', PaymentRequestStatus::Open->value)
            ->latest('id')
            ->limit(100)
            ->get()
            ->mapWithKeys(fn (PaymentRequest $request): array => [
                $request->id => sprintf(
                    '%s · %s · %s due · %s',
                    (string) $request->reference,
                    (string) $request->account()->first()?->name,
                    LocaleFormat::money($settlement->remainingCents($request), 'EUR', 'en'),
                    $request->created_at?->toDateString() ?? '',
                ),
            ])
            ->all();
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
