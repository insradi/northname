<?php

namespace App\Filament\Resources\AxTasks\Actions;

use App\Enums\RegistryOperationType;
use App\Models\AxTask;
use App\Models\User;
use App\Registry\Ax\AxTaskCompletion;
use App\Registry\Ax\AxTaskInstructions;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use LogicException;

/**
 * Taking a task, reporting it done, and saying it could not be done. Reporting a task finishes the registry
 * operation behind it, so every one of these is audited.
 */
class AxTaskActions
{
    public static function take(): Action
    {
        return Action::make('take')
            ->label(__('Take'))
            ->icon(Heroicon::OutlinedHandRaised)
            ->visible(fn (AxTask $record): bool => $record->isOpen())
            ->action(function (AxTask $record): void {
                app(AxTaskCompletion::class)->take($record, self::staff());
                $record->refresh();
                Notification::make()->success()->title(__('The task is yours.'))->send();
            });
    }

    public static function done(): Action
    {
        return Action::make('done')
            ->label(__('Mark as done'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->modalDescription(__('Report what the registry did. This finishes the operation and, for an order, delivers it to the customer.'))
            ->schema(fn (AxTask $record): array => self::form($record))
            ->visible(fn (AxTask $record): bool => $record->isOpen())
            ->action(function (AxTask $record, array $data): void {
                /** @var array{expires_at?: mixed, registry_id?: mixed, auth_code?: mixed, note?: mixed} $data */
                try {
                    app(AxTaskCompletion::class)->done($record, self::staff(), $data);
                } catch (LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(__('Task done; the operation is finished.'))->send();
            });
    }

    public static function failed(): Action
    {
        return Action::make('failed')
            ->label(__('Could not do it'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalDescription(__('The operation fails and, for a paid order, the item is refunded. The reason is emailed to the customer as you write it.'))
            ->schema([
                Textarea::make('reason')
                    ->label(__('What stopped you'))
                    ->required()
                    ->maxLength(500),
            ])
            ->visible(fn (AxTask $record): bool => $record->isOpen())
            ->action(function (AxTask $record, array $data): void {
                /** @var array<string, mixed> $data */
                $reason = $data['reason'] ?? '';

                try {
                    app(AxTaskCompletion::class)->failed($record, self::staff(), is_string($reason) ? $reason : '');
                } catch (LogicException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->warning()->title(__('Reported as not done.'))->send();
            });
    }

    /**
     * A transfer can't be done without the key, so it is shown here on purpose: once, behind a confirmation, and
     * written to the audit log. Everywhere else the auth code stays hidden (P13).
     */
    public static function showAuthCode(): Action
    {
        return Action::make('showAuthCode')
            ->label(__('Show the transfer key'))
            ->icon(Heroicon::OutlinedKey)
            ->color('warning')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->visible(fn (AxTask $record): bool => $record->registryOperation->type === RegistryOperationType::Transfer
                && filled($record->registryOperation->domain?->getAttribute('auth_code')))
            // Written down when the dialog is opened, not when it is rendered, so the log is the truth either way.
            ->mountUsing(function (AxTask $record): void {
                $domain = $record->registryOperation->domain;

                Audit::record('domain.auth_code_shown', self::staff(), [
                    'domain' => $domain?->name,
                    'task' => $record->id,
                ], $domain?->account_id);
            })
            ->modalContent(function (AxTask $record): HtmlString {
                $code = $record->registryOperation->domain?->getAttribute('auth_code');

                return new HtmlString('<p class="font-mono text-lg break-all">'.e(is_string($code) ? $code : '').'</p>');
            });
    }

    /**
     * @return list<Field>
     */
    private static function form(AxTask $record): array
    {
        $needs = app(AxTaskInstructions::class)->needs($record);

        $fields = match ($needs) {
            AxTaskInstructions::NEEDS_EXPIRY => [
                DatePicker::make('expires_at')
                    ->label(__('Expiry date the registry now shows'))
                    ->required()
                    ->helperText(__('Take it from the registry, not from the calendar.')),
                TextInput::make('registry_id')
                    ->label(__("The registry's own id for the domain, if it shows one"))
                    ->maxLength(100),
            ],
            AxTaskInstructions::NEEDS_AUTH_CODE => [
                TextInput::make('auth_code')
                    ->label(__('Transfer key'))
                    ->required()
                    ->maxLength(255)
                    ->helperText(__('Stored encrypted on the domain and never shown in the admin again.')),
            ],
            default => [],
        };

        $fields[] = Textarea::make('note')
            ->label(__('Note (optional)'))
            ->maxLength(500);

        return $fields;
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
