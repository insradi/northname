<?php

namespace App\Filament\Resources\RegistryDrifts\Actions;

use App\Enums\DriftField;
use App\Models\Domain;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\User;
use App\Registry\Reconciliation\DriftText;
use App\Registry\Reconciliation\RegistryDrifts;
use App\Registry\Reconciliation\RegistryReconciliation;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use LogicException;

/**
 * What staff do with a difference (P43): accept the registry's value, dismiss it, or ask the registry again. The
 * first two are audited (RegistryDrifts).
 */
class RegistryDriftActions
{
    public static function accept(): Action
    {
        return Action::make('acceptDrift')
            ->label(__('Accept the registry’s value'))
            ->icon(Heroicon::OutlinedCheck)
            ->requiresConfirmation()
            ->modalDescription(function (RegistryDrift $record): string {
                if ($record->field === DriftField::Missing) {
                    return 'The registry no longer has '.$record->domain_name.' in Northname’s account. Say what happened; moving away alerts the domain’s owners.';
                }

                $text = 'Northname’s record of '.$record->domain_name.' changes from “'.DriftText::ours($record).'” to “'.DriftText::theirs($record).'”.';
                $partner = app(RegistryDrifts::class)->partner($record);

                if ($partner !== null) {
                    $text .= ' The '.mb_strtolower($partner->field->getLabel()).' changes with it, to “'.DriftText::theirs($partner).'”: the two are one change at the registry.';
                }

                return $text.' Nothing is sent to the registry.';
            })
            ->schema(fn (RegistryDrift $record): array => $record->field === DriftField::Missing ? [
                Select::make('outcome')
                    ->label(__('What happened'))
                    ->required()
                    ->options([
                        RegistryDrifts::MOVED_AWAY => 'It moved to another registrar',
                        RegistryDrifts::DELETED => 'It was deleted',
                    ]),
            ] : [])
            ->visible(fn (RegistryDrift $record): bool => $record->isOpen() && $record->field->acceptable() && $record->domain_id !== null)
            ->action(function (RegistryDrift $record, array $data): void {
                /** @var array{outcome?: mixed} $data */
                $outcome = is_string($data['outcome'] ?? null) ? $data['outcome'] : null;

                try {
                    app(RegistryDrifts::class)->accept($record, self::staff(), $outcome);
                } catch (InvalidArgumentException|LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__(':brand’s record now matches the registry.'))->send();
            });
    }

    public static function dismiss(): Action
    {
        return Action::make('dismissDrift')
            ->label(__('Dismiss'))
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('gray')
            ->modalDescription(__('The difference is kept for the record and not raised again while it stays the same. A registry that renews a domain by itself is switched off at the registry; the next check then clears it.'))
            ->schema([
                Textarea::make('note')->label(__('Why it doesn’t matter'))->required()->maxLength(500),
            ])
            ->visible(fn (RegistryDrift $record): bool => $record->isOpen())
            ->action(function (RegistryDrift $record, array $data): void {
                /** @var array{note?: mixed} $data */
                try {
                    app(RegistryDrifts::class)->dismiss($record, self::staff(), is_string($data['note'] ?? null) ? $data['note'] : '');
                } catch (InvalidArgumentException|LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Dismissed.'))->send();
            });
    }

    public static function checkAgain(): Action
    {
        return Action::make('checkDriftAgain')
            ->label(__('Check again'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->visible(fn (RegistryDrift $record): bool => $record->isOpen() && $record->domain_id !== null)
            ->action(function (RegistryDrift $record): void {
                self::staff();
                $domain = $record->domain()->first();

                if (! $domain instanceof Domain) {
                    Notification::make()->danger()->title(__('The domain is no longer in :brand.'))->send();

                    return;
                }

                app(RegistryReconciliation::class)->checkDomain($domain, RegistryCheck::STAFF);
                Notification::make()->success()->title(__('Asked the registry again. The list shows the answer once it arrives.'))->send();
            });
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
