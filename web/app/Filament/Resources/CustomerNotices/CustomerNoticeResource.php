<?php

namespace App\Filament\Resources\CustomerNotices;

use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\RegistryBackend;
use App\Filament\AuditTrail;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\CustomerNotices\Actions\NoticeActions;
use App\Filament\Resources\CustomerNotices\Pages\CreateCustomerNotice;
use App\Filament\Resources\CustomerNotices\Pages\EditCustomerNotice;
use App\Filament\Resources\CustomerNotices\Pages\ListCustomerNotices;
use App\Filament\Resources\CustomerNotices\Pages\ViewCustomerNotice;
use App\Filament\Resources\CustomerNotices\RelationManagers\DeliveriesRelationManager;
use App\Models\Account;
use App\Models\CustomerNotice;
use App\Models\CustomerNoticeDelivery;
use App\Notices\Audience;
use App\Notices\NoticeSender;
use App\Registry\Reconciliation\RegistryReconciliation;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * Admin → Support → Notices (P56): what every customer has to know, written once in each of the shop's languages. A draft can be
 * changed until an owner sends it with their authenticator code (NoticeActions); App\Notices\NoticeSender does the rest.
 */
class CustomerNoticeResource extends Resource
{
    /** Accounts nobody can be written to that are named on the page; the others are counted. */
    private const NAMED = 50;

    protected static ?string $model = CustomerNotice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?string $slug = 'notices';

    protected static ?string $navigationLabel = 'Notices';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Support';
    }

    public static function getModelLabel(): string
    {
        return 'notice';
    }

    public static function getPluralModelLabel(): string
    {
        return 'notices to customers';
    }

    public static function form(Schema $schema): Schema
    {
        $kind = fn (Get $get): ?CustomerNoticeKind => self::kind($get('kind'));
        $audience = fn (Get $get): ?CustomerNoticeAudience => self::audience($get('audience'));

        return $schema->components([
            Section::make('What it is about')
                ->schema([
                    Select::make('kind')
                        ->options(CustomerNoticeKind::class)
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (mixed $state, Set $set): mixed => $set('tell_holders', self::kind($state)?->concernsHolders() === true))
                        ->hintAction(NoticeActions::usualText())
                        ->helperText(fn (Get $get): string => match (true) {
                            $kind($get)?->leastDays() !== null => "Customers have to have it at least {$kind($get)->leastDays()} days before the day.",
                            in_array($kind($get), [CustomerNoticeKind::Prohibited, CustomerNoticeKind::Incident], true) => 'Customers have to hear of this without delay.',
                            default => 'Only what customers need to know for their contract or their domains. Advertising needs their consent.',
                        }),
                    DatePicker::make('takes_effect_on')
                        ->label('Takes effect on')
                        ->required(fn (Get $get): bool => $kind($get)?->needsDate() === true)
                        ->helperText('Write :date in the texts where the day belongs: each reader sees it in their own language.'),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('Who hears of it')
                ->schema([
                    Select::make('audience')
                        ->label('By email')
                        ->options(CustomerNoticeAudience::class)
                        ->default(CustomerNoticeAudience::Everybody->value)
                        ->required()
                        ->live()
                        ->helperText('The owners of each account, and for an incident those who look after its technical side. Whoever is in several accounts gets one email.'),
                    DateTimePicker::make('shown_until')
                        ->label('On every page of the site until')
                        ->seconds(false)
                        ->helperText('UTC. Empty: not there. It works while email doesn’t.'),
                    CheckboxList::make('registries')
                        ->options(self::registries())
                        ->required()
                        ->visible(fn (Get $get): bool => $audience($get) === CustomerNoticeAudience::Registries),
                    Textarea::make('domains')
                        ->label('Domains')
                        ->rows(6)
                        ->required()
                        ->visible(fn (Get $get): bool => $audience($get) === CustomerNoticeAudience::Listed)
                        ->formatStateUsing(fn (mixed $state): string => is_array($state) ? implode("\n", $state) : (string) $state)
                        ->helperText('One on each line. The accounts they are in are told.'),
                    Toggle::make('tell_holders')
                        ->label('Also holders who aren’t in the account')
                        ->visible(fn (Get $get): bool => $audience($get) !== CustomerNoticeAudience::Site)
                        ->helperText('For a shop that closes down: whoever holds a domain has to know, also when somebody else looks after it for them.'),
                ])
                ->columns(2)
                ->columnSpanFull(),
            ...array_map(fn (string $locale): Section => Section::make('In '.Locales::englishName($locale))
                ->description($locale === Locales::default() ? '**bold**, - points and [links](route:legal.terms) work as in the shop’s other texts. :brand is the shop’s name. What stands in {{two brackets}} has to be filled in or taken out.' : null)
                ->schema([
                    TextInput::make("texts.{$locale}.subject")->label('Subject')->maxLength(200),
                    Textarea::make("texts.{$locale}.body")->label('Text')->rows(16)->maxLength(20000),
                ])
                ->columnSpanFull(), Locales::codes()),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Before it can be sent')
                ->visible(fn (CustomerNotice $record): bool => $record->isDraft() && self::waitsFor($record) !== [])
                ->schema([
                    TextEntry::make('waits_for')
                        ->hiddenLabel()
                        ->state(fn (CustomerNotice $record): array => self::waitsFor($record))
                        ->listWithLineBreaks()
                        ->bulleted(),
                ])
                ->columnSpanFull(),
            Section::make('Notice')
                ->columns(3)
                ->schema([
                    TextEntry::make('kind'),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('takes_effect_on')->label('Takes effect on')->date()->placeholder('-'),
                    TextEntry::make('audience')->label('By email')->state(fn (CustomerNotice $record): string => self::audienceText($record))->columnSpan(2),
                    TextEntry::make('shown_until')->label('On the site until')->dateTime()->placeholder('Not on the site')
                        ->color(fn (CustomerNotice $record): ?string => $record->isOnSite() ? 'success' : null),
                    TextEntry::make('writer.name')->label('Written by')->placeholder('-'),
                    TextEntry::make('sender.name')->label('Sent by')->placeholder('-'),
                    TextEntry::make('started_at')->label('Sent')->dateTime()->placeholder('-'),
                ])
                ->columnSpanFull(),
            Section::make('Who has it')
                ->visible(fn (CustomerNotice $record): bool => ! $record->isDraft() && $record->audience !== CustomerNoticeAudience::Site)
                ->columns(3)
                ->schema([
                    TextEntry::make('told')->label('Accounts told')->state(fn (CustomerNotice $record): string => (string) app(NoticeSender::class)->told($record)),
                    TextEntry::make('waiting')->label('Accounts still waiting')->state(fn (CustomerNotice $record): string => (string) Audience::waiting($record)->count()),
                    TextEntry::make('in_trouble')->label('Mailboxes it didn’t reach')->state(fn (CustomerNotice $record): string => (string) CustomerNoticeDelivery::troubled($record->deliveries()->getQuery())->count())
                        ->helperText('Listed below. Try another way: by phone, or at the holder’s address.'),
                    TextEntry::make('unreachable')
                        ->label('Accounts with nobody to write to')
                        ->state(fn (CustomerNotice $record): HtmlString => self::unreachable($record))
                        ->helperText('Nobody in them has an address, or none that was ever confirmed.')
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            ...array_map(fn (string $locale): Section => Section::make('In '.Locales::englishName($locale))
                ->schema([
                    TextEntry::make("subject_{$locale}")->label('Subject')->state(fn (CustomerNotice $record): string => $record->text($locale)->subject)->placeholder('-'),
                    TextEntry::make("body_{$locale}")->label('Text')->state(fn (CustomerNotice $record): HtmlString => self::shown($record, $locale))->prose(),
                ])
                ->columnSpanFull(), Locales::codes()),
            AuditTrail::section(fn (CustomerNotice $record): array => AuditTrail::naming('notice', $record->uuid, null)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('subject')->state(fn (CustomerNotice $record): string => $record->title())->wrap(),
                TextColumn::make('kind'),
                TextColumn::make('status')->badge(),
                TextColumn::make('takes_effect_on')->label('Takes effect on')->date()->placeholder('-')->sortable(),
                TextColumn::make('started_at')->label('Sent')->dateTime()->placeholder('-')->sortable(),
                TextColumn::make('told')->label('Accounts told')->state(fn (CustomerNotice $record): string => $record->isDraft() ? '-' : (string) app(NoticeSender::class)->told($record)),
                TextColumn::make('site')->label('On the site')->state(fn (CustomerNotice $record): string => $record->isOnSite() ? 'until '.$record->shown_until?->format('Y-m-d H:i') : '-'),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * What the form gives, as the table has it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function tidy(array $data): array
    {
        $audience = self::audience($data['audience'] ?? null);
        $texts = is_array($data['texts'] ?? null) ? $data['texts'] : [];
        $lines = is_string($data['domains'] ?? null) ? (preg_split('/[\s,;]+/', $data['domains']) ?: []) : [];
        $names = array_map(fn (string $line): string => LocaleFormat::domainToAscii($line) ?? $line, array_filter($lines, fn (string $line): bool => $line !== ''));

        return [
            ...$data,
            'registries' => $audience === CustomerNoticeAudience::Registries ? array_values((array) ($data['registries'] ?? [])) : null,
            'domains' => $audience === CustomerNoticeAudience::Listed ? array_values(array_unique($names)) : null,
            'tell_holders' => $audience !== CustomerNoticeAudience::Site && (bool) ($data['tell_holders'] ?? false),
            'texts' => array_combine(Locales::codes(), array_map(fn (string $locale): array => [
                'subject' => self::text($texts, $locale, 'subject'),
                'body' => self::text($texts, $locale, 'body'),
            ], Locales::codes())),
        ];
    }

    /**
     * Whose accounts, as staff read it.
     */
    public static function audienceText(CustomerNotice $notice): string
    {
        $who = match ($notice->audience) {
            CustomerNoticeAudience::Registries => 'Accounts with a domain at '.implode(', ', array_map(fn (string $registry): string => self::registries()[$registry] ?? $registry, $notice->registries ?? [])),
            CustomerNoticeAudience::Listed => 'The accounts of '.implode(', ', array_slice($notice->domains ?? [], 0, 10)).(count($notice->domains ?? []) > 10 ? ' and '.(count($notice->domains ?? []) - 10).' more' : ''),
            default => $notice->audience->getLabel(),
        };

        return $who.($notice->tell_holders ? ', and holders who aren’t in the account' : '');
    }

    public static function kind(mixed $value): ?CustomerNoticeKind
    {
        return $value instanceof CustomerNoticeKind ? $value : (is_string($value) ? CustomerNoticeKind::tryFrom($value) : null);
    }

    private static function audience(mixed $value): ?CustomerNoticeAudience
    {
        return $value instanceof CustomerNoticeAudience ? $value : (is_string($value) ? CustomerNoticeAudience::tryFrom($value) : null);
    }

    /**
     * @return array<string, string>
     */
    private static function registries(): array
    {
        $registries = [];

        foreach (RegistryBackend::cases() as $backend) {
            $registries[$backend->value] = RegistryReconciliation::registryName($backend);
        }

        return $registries;
    }

    /**
     * @param  array<array-key, mixed>  $texts
     */
    private static function text(array $texts, string $locale, string $part): string
    {
        $value = is_array($texts[$locale] ?? null) ? ($texts[$locale][$part] ?? null) : null;

        return is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : '';
    }

    /**
     * @return list<string>
     */
    private static function waitsFor(CustomerNotice $record): array
    {
        $late = NoticeSender::late($record);

        return [...NoticeSender::problems($record), ...($late === null ? [] : [$late])];
    }

    /**
     * The text as customers read it, or as it stands while a link in it leads nowhere.
     */
    private static function shown(CustomerNotice $record, string $locale): HtmlString
    {
        $text = $record->text($locale);

        return rescue(fn (): HtmlString => $text->html(), new HtmlString(nl2br(e($text->body))), report: false);
    }

    private static function unreachable(CustomerNotice $record): HtmlString
    {
        $accounts = Audience::unreachable($record)->with(['contacts' => fn ($contacts) => $contacts->orderByDesc('is_default')->orderBy('id')])->orderBy('name')->limit(self::NAMED)->get();

        if ($accounts->isEmpty()) {
            return new HtmlString('None.');
        }

        $more = Audience::unreachable($record)->count() - $accounts->count();
        $rows = $accounts->map(function (Account $account): string {
            $phone = trim((string) $account->contacts->first()?->phone);

            return '<a class="underline" href="'.e(AccountResource::getUrl('view', ['record' => $account])).'">'.e($account->name).'</a>'.($phone === '' ? '' : ' ('.e($phone).')');
        })->all();

        return new HtmlString(implode('<br>', $rows).($more > 0 ? "<br>and {$more} more" : ''));
    }

    public static function getRelations(): array
    {
        return [
            DeliveriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomerNotices::route('/'),
            'create' => CreateCustomerNotice::route('/create'),
            'view' => ViewCustomerNotice::route('/{record}'),
            'edit' => EditCustomerNotice::route('/{record}/edit'),
        ];
    }
}
