<?php

namespace App\Filament\Resources\DomainConnectTemplates\Actions;

use App\Dns\DomainConnect\TemplateImport;
use App\Enums\DomainConnectTemplateStatus;
use App\Models\DomainConnectTemplate;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use RuntimeException;

/**
 * Importing, approving and disabling Domain Connect templates (P63). TemplateImport checks and audits; these actions
 * only collect the answers.
 */
class DomainConnectTemplateActions
{
    public static function import(): Action
    {
        return Action::make('importTemplate')
            ->label('Import a template')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->modalDescription('Read the template on GitHub first. Give the address of its raw file at a fixed commit (open the file, press "y" for the permanent link, then "Raw"), or paste the JSON you read. It waits for approval before any service can use it.')
            ->schema([
                TextInput::make('url')
                    ->label('Raw file at a fixed commit')
                    ->placeholder(config()->string('northname.dns.domain_connect.template_source').'<commit>/<provider>.<service>.json')
                    ->url()
                    ->maxLength(500),
                Textarea::make('json')
                    ->label('Or the template itself')
                    ->rows(10)
                    ->maxLength(200000),
            ])
            ->action(function (array $data): void {
                /** @var array{url?: mixed, json?: mixed} $data */
                try {
                    $record = app(TemplateImport::class)->import(
                        is_string($data['url'] ?? null) ? $data['url'] : null,
                        is_string($data['json'] ?? null) ? $data['json'] : null,
                        self::staff(),
                    );
                } catch (RuntimeException $exception) {
                    Notification::make()->danger()->title('Not imported')->body($exception->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(sprintf('%s/%s imported. Approve it once you have checked it.', $record->getAttribute('provider_id'), $record->getAttribute('service_id')))
                    ->send();
            });
    }

    public static function approve(): Action
    {
        return Action::make('approveTemplate')
            ->label('Approve')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('Services can then send customers links to apply this template. Customers still see every change and agree to it first.')
            ->visible(fn (DomainConnectTemplate $record): bool => $record->status !== DomainConnectTemplateStatus::Approved)
            ->action(function (DomainConnectTemplate $record): void {
                app(TemplateImport::class)->approve($record, self::staff());
                Notification::make()->success()->title('Approved.')->send();
            });
    }

    public static function disable(): Action
    {
        return Action::make('disableTemplate')
            ->label('Disable')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Links from this service stop working at once. Records already set up stay in customers’ zones.')
            ->visible(fn (DomainConnectTemplate $record): bool => $record->status !== DomainConnectTemplateStatus::Disabled)
            ->action(function (DomainConnectTemplate $record): void {
                app(TemplateImport::class)->disable($record, self::staff());
                Notification::make()->success()->title('Disabled.')->send();
            });
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
