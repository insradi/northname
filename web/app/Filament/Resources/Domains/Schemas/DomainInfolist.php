<?php

namespace App\Filament\Resources\Domains\Schemas;

use App\Enums\DriftStatus;
use App\Filament\AuditTrail;
use App\Filament\Resources\Accounts\AccountResource;
use App\Forwarding\WebHost;
use App\Forwarding\WebHosts;
use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\PromoCode;
use App\Models\RegistryDrift;
use App\Models\RegistryOperation;
use App\Promotions\PromoTexts;
use App\Registry\Reconciliation\DriftText;
use App\ServiceBox\ServiceBox;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;

/**
 * A domain in sections (P45): what it is, what the registry holds, the latest work on it, any open difference with the
 * registry (P43), and its history. The transfer auth code is deliberately not shown: revealing it is a separate,
 * audited action (P40).
 */
class DomainInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Summary')
                    ->schema([
                        TextEntry::make('unicode_name')
                            ->label('Domain'),
                        TextEntry::make('status')
                            ->badge(),
                        TextEntry::make('account.name')
                            ->label('Account')
                            ->url(fn (Domain $record): string => AccountResource::getUrl('view', ['record' => $record->account_id])),
                        TextEntry::make('name')
                            ->label('ASCII name')
                            ->fontFamily(FontFamily::Mono),
                        TextEntry::make('tld.backend')
                            ->label('Registry')
                            ->badge(),
                        TextEntry::make('expires_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('registered_at')
                            ->dateTime()
                            ->placeholder('-'),
                        IconEntry::make('auto_renew')
                            ->label('Automatic renewal')
                            ->boolean(),
                        // Kept from the order it came with (P71).
                        TextEntry::make('renewal_discount')
                            ->label('Discount on renewals')
                            ->state(fn (Domain $record): array => $record->promoCodes()->orderBy('promo_codes.id')->get()
                                ->map(fn (PromoCode $code): string => $code->code.': '.PromoTexts::gives($code))
                                ->all())
                            ->listWithLineBreaks()
                            ->visible(fn (Domain $record): bool => $record->promoCodes()->exists()),
                        TextEntry::make('created_at')
                            ->dateTime(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('At the registry')
                    ->schema([
                        TextEntry::make('registry_id')
                            ->placeholder('-'),
                        IconEntry::make('transfer_lock')
                            ->boolean(),
                        TextEntry::make('whois_privacy')
                            ->label('WHOIS privacy')
                            ->state(fn (Domain $record): string => self::publicRecord($record)),
                        TextEntry::make('last_synced_at')
                            ->label('Last compared')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('nameservers.hostname')
                            ->label('Nameservers')
                            ->fontFamily(FontFamily::Mono)
                            ->listWithLineBreaks()
                            ->placeholder('None'),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                // Web forwarding and the parked page (P61), where there is a service box.
                Section::make('On the web')
                    ->visible(fn (): bool => ServiceBox::inUse())
                    ->schema([
                        RepeatableEntry::make('web_hosts')
                            ->hiddenLabel()
                            ->state(fn (Domain $record): array => array_map(fn (WebHost $host): array => [
                                'name' => $host->host,
                                'shows' => match ($host->shows) {
                                    WebHost::FORWARD => 'Forwarded',
                                    WebHost::SALE => 'Page: for sale',
                                    WebHost::SUSPENDED => 'Page: suspended',
                                    default => 'Page: registered here',
                                },
                                'target' => $host->forward?->target,
                            ], array_values(app(WebHosts::class)->of($record))))
                            ->schema([
                                TextEntry::make('name')->fontFamily(FontFamily::Mono),
                                TextEntry::make('shows')->badge(),
                                TextEntry::make('target')->label('Visitors arrive at')->fontFamily(FontFamily::Mono)->placeholder('-'),
                            ])
                            ->columns(3)
                            ->placeholder('Nothing: neither forwarded nor parked.'),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
                // Email forwarding (P62), the same.
                Section::make('Email forwarding')
                    ->visible(fn (): bool => ServiceBox::inUse())
                    ->schema([
                        RepeatableEntry::make('forwarded_addresses')
                            ->hiddenLabel()
                            ->state(fn (Domain $record): array => $record->mailAliases()->with('destinations')->get()
                                ->map(fn (MailAlias $alias): array => [
                                    'address' => $alias->address(),
                                    'mailboxes' => $alias->destinations->pluck('address')->implode(', '),
                                    'state' => match (true) {
                                        $alias->paused_at !== null => 'Paused: '.($alias->pause_reason?->getLabel() ?? '?'),
                                        ! $alias->enabled => 'Off',
                                        default => 'On',
                                    },
                                ])
                                ->all())
                            ->schema([
                                TextEntry::make('address')->fontFamily(FontFamily::Mono),
                                TextEntry::make('mailboxes')->label('Goes to')->fontFamily(FontFamily::Mono)->placeholder('-'),
                                TextEntry::make('state')->badge(),
                            ])
                            ->columns(3)
                            ->placeholder('No addresses.'),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
                Section::make('Registry operations')
                    ->description('The latest ten.')
                    ->schema([
                        RepeatableEntry::make('latest_operations')
                            ->hiddenLabel()
                            ->state(fn (Domain $record): array => RegistryOperation::query()
                                ->where('domain_id', $record->id)
                                ->latest('id')
                                ->limit(10)
                                ->get()
                                ->map(fn (RegistryOperation $operation): array => [
                                    'type' => $operation->type,
                                    'status' => $operation->status,
                                    'created_at' => $operation->getAttribute('created_at'),
                                    'error_code' => $operation->getAttribute('error_code'),
                                ])
                                ->all())
                            ->schema([
                                TextEntry::make('type')->badge(),
                                TextEntry::make('status')->badge(),
                                TextEntry::make('created_at')->dateTime(),
                                TextEntry::make('error_code')->placeholder('-'),
                            ])
                            ->columns(4)
                            ->placeholder('None.'),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
                Section::make('Open differences with the registry')
                    ->schema([
                        RepeatableEntry::make('open_drifts')
                            ->hiddenLabel()
                            ->state(fn (Domain $record): array => RegistryDrift::query()
                                ->where('domain_id', $record->id)
                                ->where('status', DriftStatus::Open->value)
                                ->get()
                                ->map(fn (RegistryDrift $drift): array => [
                                    'field' => $drift->field,
                                    'ours' => DriftText::ours($drift),
                                    'theirs' => DriftText::theirs($drift),
                                ])
                                ->all())
                            ->schema([
                                TextEntry::make('field')->label('Difference')->badge(),
                                TextEntry::make('ours')->label('Northname'),
                                TextEntry::make('theirs')->label('Registry'),
                            ])
                            ->columns(3)
                            ->placeholder('None: the last check agreed.'),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
                AuditTrail::section(fn (Domain $record): array => AuditTrail::naming('domain', $record->name, $record->account_id)),
            ]);
    }

    /**
     * What everyone can look up about the holder (P67).
     */
    public static function publicRecord(Domain $domain): string
    {
        return match (true) {
            $domain->tld?->supports_privacy === null => 'By the registry\'s own rules',
            $domain->tld->supports_privacy === false => 'Not possible for this ending',
            $domain->whois_privacy === null => 'Not known',
            default => $domain->whois_privacy ? 'On: the holder is hidden' : 'Off: the holder is public',
        };
    }
}
