<?php

namespace App\Filament\Resources\DomainConnectTemplates;

use App\Enums\DomainConnectTemplateStatus;
use App\Filament\Resources\DomainConnectTemplates\Pages\ListDomainConnectTemplates;
use App\Filament\Resources\DomainConnectTemplates\Pages\ViewDomainConnectTemplate;
use App\Models\DomainConnectTemplate;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Domain Connect templates (P63): the services that may set up their records in customers' zones. Staff import each
 * one after reading it, from Domain-Connect/Templates at a fixed commit, and approve it before any service can use
 * it. Read-only otherwise; every step is audited (App\Dns\DomainConnect\TemplateImport).
 */
class DomainConnectTemplateResource extends Resource
{
    protected static ?string $model = DomainConnectTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static ?string $recordTitleAttribute = 'service_id';

    protected static ?string $navigationLabel = 'Domain Connect templates';

    public static function getNavigationGroup(): ?string
    {
        return 'DNS';
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = DomainConnectTemplate::query()->where('status', DomainConnectTemplateStatus::Pending->value)->count();

        return $pending === 0 ? null : (string) $pending;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('provider_id')->label('Provider ID'),
            TextEntry::make('service_id')->label('Service ID'),
            TextEntry::make('names')
                ->label('Shown to customers as')
                ->state(fn (DomainConnectTemplate $record): string => ($record->toTemplate()->providerName ?? '?').' · '.($record->toTemplate()->serviceName ?? '?')),
            TextEntry::make('version'),
            TextEntry::make('status')->badge(),
            TextEntry::make('signing')
                ->label('Links must be signed')
                ->state(function (DomainConnectTemplate $record): string {
                    $key = $record->toTemplate()?->syncPubKeyDomain;

                    return $key === null
                        ? 'No: anyone can send a customer a link. Customers are warned only if the template asks (warnPhishing).'
                        : 'Yes, with the key under '.$key;
                }),
            TextEntry::make('redirects')
                ->label('May send customers back to')
                ->state(fn (DomainConnectTemplate $record): string => $record->toTemplate()->syncRedirectDomain ?? 'Only where a signed link says'),
            TextEntry::make('source_url')->label('Imported from')->placeholder('Pasted')->columnSpanFull(),
            TextEntry::make('sha256')->label('SHA-256')->columnSpanFull(),
            TextEntry::make('importedBy.name')->label('Imported by')->placeholder('-'),
            TextEntry::make('updated_at')->label('Imported')->dateTime(),
            TextEntry::make('approvedBy.name')->label('Approved by')->placeholder('-'),
            TextEntry::make('approved_at')->label('Approved')->dateTime()->placeholder('-'),
            TextEntry::make('template')
                ->label('Template')
                ->state(fn (DomainConnectTemplate $record): string => self::pretty($record->template))
                ->fontFamily(FontFamily::Mono)
                ->extraAttributes(['style' => 'white-space: pre-wrap'])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('provider_id')->label('Provider ID')->searchable(),
                TextColumn::make('service_id')->label('Service ID')->searchable(),
                TextColumn::make('version'),
                TextColumn::make('status')->badge(),
                TextColumn::make('signed')
                    ->label('Signed links')
                    ->state(fn (DomainConnectTemplate $record): string => $record->toTemplate()?->syncPubKeyDomain === null ? 'No' : 'Yes'),
                TextColumn::make('updated_at')->label('Imported')->dateTime()->sortable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDomainConnectTemplates::route('/'),
            'view' => ViewDomainConnectTemplate::route('/{record}'),
        ];
    }

    private static function pretty(string $json): string
    {
        $decoded = json_decode($json);

        return $decoded === null ? $json : (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
