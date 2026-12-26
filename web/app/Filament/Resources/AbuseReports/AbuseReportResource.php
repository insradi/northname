<?php

namespace App\Filament\Resources\AbuseReports;

use App\Abuse\DomainSuspensions;
use App\Enums\AbuseCategory;
use App\Enums\AbuseReportStatus;
use App\Filament\AuditTrail;
use App\Filament\Resources\AbuseReports\Pages\ListAbuseReports;
use App\Filament\Resources\AbuseReports\Pages\ViewAbuseReport;
use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\Domains\Schemas\DomainInfolist;
use App\Models\AbuseReport;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Admin → Abuse → Reports (P48): every abuse report except child sexual abuse material, which has a restricted queue
 * of its own (RestrictedAbuseReportResource). Read-only; handled through AbuseReportActions.
 */
class AbuseReportResource extends Resource
{
    protected static ?string $model = AbuseReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?string $slug = 'abuse-reports';

    protected static ?string $navigationLabel = 'Reports';

    protected static ?int $navigationSort = 1;

    /** Whether this is the restricted queue (child sexual abuse material only) or the ordinary one (the rest). */
    protected static bool $restricted = false;

    public static function getNavigationGroup(): ?string
    {
        return 'Abuse';
    }

    public static function getModelLabel(): string
    {
        return 'abuse report';
    }

    /**
     * Only this queue's reports.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('category', static::$restricted ? '=' : '!=', AbuseCategory::Csam->value);
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = static::getEloquentQuery()->where('status', AbuseReportStatus::New->value)->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $overdue = static::getEloquentQuery()
            ->where('status', AbuseReportStatus::New->value)
            ->where('respond_by', '<=', now())
            ->exists();

        return $overdue ? 'danger' : 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Handle with care')
                ->description('Do not open these addresses. Suspend the domain, pass the addresses on to the police or a hotline, and record their reference. The holder is never notified.')
                ->visible(fn (AbuseReport $record): bool => $record->isRestricted())
                ->schema([]),
            Section::make('Report')
                ->columns(3)
                ->schema([
                    TextEntry::make('reference')->state(fn (AbuseReport $record): string => $record->reference()),
                    TextEntry::make('created_at')->label('Received')->dateTime(),
                    TextEntry::make('source')->formatStateUsing(fn (string $state): string => match ($state) {
                        AbuseReport::SOURCE_WEB => 'The public form',
                        AbuseReport::SOURCE_EMAIL => 'An email to abuse@',
                        default => 'Entered by staff',
                    }),
                    TextEntry::make('category')->badge(),
                    TextEntry::make('domain_name')->label('Reported'),
                    TextEntry::make('reporter_is_authority')->label('From an authority')->formatStateUsing(fn (bool $state): string => $state ? 'Yes' : 'No'),
                    // As sent, escaped: never a link, so nobody opens an address by accident.
                    TextEntry::make('evidence')
                        ->columnSpanFull()
                        ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(nl2br(e($state)))),
                ]),
            Section::make('Reporter')
                ->columns(3)
                ->schema([
                    TextEntry::make('reporter_name')->label('Name')->placeholder('-'),
                    TextEntry::make('reporter_email')->label('Email')->placeholder('- (no receipt)'),
                    TextEntry::make('reporter_organisation')->label('Organisation')->placeholder('-'),
                    TextEntry::make('locale')->label('Language'),
                    TextEntry::make('acknowledged_at')->label('Receipt sent')->dateTime()->placeholder('-'),
                    TextEntry::make('ip')->label('Sent from')->placeholder('-'),
                ]),
            Section::make('Handling')
                ->columns(3)
                ->schema([
                    TextEntry::make('status')->badge(),
                    TextEntry::make('respond_by')
                        ->label('Review by')
                        ->dateTime()
                        ->color(fn (AbuseReport $record): ?string => $record->isOverdue() ? 'danger' : null),
                    TextEntry::make('takenBy.email')->label('Taken by')->placeholder('-'),
                    TextEntry::make('holder_notified_at')->label('Holder notified')->dateTime()->placeholder('-'),
                    TextEntry::make('hotline_reference')->label('Police or hotline reference')->placeholder('-')
                        ->visible(fn (AbuseReport $record): bool => $record->isRestricted()),
                    TextEntry::make('outcome')->placeholder('-'),
                    TextEntry::make('closedBy.email')->label('Closed by')->placeholder('-'),
                    TextEntry::make('closed_at')->label('Closed')->dateTime()->placeholder('-'),
                    TextEntry::make('closing_note')->label('Note')->placeholder('-')->columnSpanFull(),
                ]),
            Section::make('Domain')
                ->columns(3)
                ->visible(fn (AbuseReport $record): bool => $record->domain_id !== null)
                ->schema([
                    TextEntry::make('domain.name')
                        ->label('Northname domain')
                        ->url(fn (AbuseReport $record): ?string => $record->domain === null ? null : DomainResource::getUrl('view', ['record' => $record->domain])),
                    TextEntry::make('domain.status')->label('Registration')->badge(),
                    TextEntry::make('domain.suspended_at')->label('Suspended since')->dateTime()->placeholder('Not suspended'),
                    // Whether there is anything to ask for in a request for registration data (P67).
                    TextEntry::make('public_record')->label('WHOIS privacy')->state(fn (AbuseReport $record): string => $record->domain === null ? '-' : DomainInfolist::publicRecord($record->domain)),
                    TextEntry::make('hold')
                        ->label('Hold at the registry')
                        ->state(fn (AbuseReport $record): string => self::holdState($record)),
                ]),
            AuditTrail::section(fn (AbuseReport $record): array => AuditTrail::naming('abuse_report', $record->uuid, null)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')->state(fn (AbuseReport $record): string => $record->reference()),
                TextColumn::make('created_at')->label('Received')->dateTime()->sortable(),
                TextColumn::make('domain_name')->label('Domain')->searchable(),
                TextColumn::make('category')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('respond_by')
                    ->label('Review by')
                    ->dateTime()
                    ->sortable()
                    ->color(fn (AbuseReport $record): ?string => $record->isOverdue() ? 'danger' : null),
                IconColumn::make('reporter_is_authority')->label('Authority')->boolean(),
                IconColumn::make('suspended')
                    ->label('Suspended')
                    ->boolean()
                    ->state(fn (AbuseReport $record): bool => $record->domain?->isSuspended() === true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(AbuseReportStatus::class),
                SelectFilter::make('category')->options(AbuseCategory::class),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * Where the registry hold stands: done, on its way, or done by staff because the registry has no API for it.
     */
    private static function holdState(AbuseReport $record): string
    {
        $domain = $record->domain;

        if ($domain === null) {
            return '-';
        }

        $suspensions = app(DomainSuspensions::class);
        $pending = $suspensions->pending($domain);

        if ($pending !== null) {
            return 'On its way to the registry ('.$pending->status->getLabel().')';
        }

        return $suspensions->canHold($domain)
            ? 'Northname sets it at the registry'
            : 'Set by staff in the registry’s own panel';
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
            'index' => ListAbuseReports::route('/'),
            'view' => ViewAbuseReport::route('/{record}'),
        ];
    }
}
