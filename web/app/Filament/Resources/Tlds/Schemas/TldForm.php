<?php

namespace App\Filament\Resources\Tlds\Schemas;

use App\Enums\RegistryBackend;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class TldForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Ending'))
                ->schema([
                    TextInput::make('name')
                        ->label(__('Ending without the dot'))
                        ->required()
                        ->maxLength(63)
                        ->rule('regex:/^[A-Za-z0-9][A-Za-z0-9.-]*$/')
                        ->unique(ignoreRecord: true)
                        ->helperText(__('ASCII, lowercase, e.g. fi'))
                        ->dehydrateStateUsing(fn (string $state): string => mb_strtolower(trim($state))),
                    TextInput::make('backend')
                        ->label(__('Registry backend'))
                        ->required()
                        ->datalist(array_column(RegistryBackend::cases(), 'value'))
                        ->helperText(__('fi_epp, ax_manual, dynadot or ovh'))
                        ->rule('in:'.implode(',', array_column(RegistryBackend::cases(), 'value'))),
                    Toggle::make('is_active')
                        ->label(__('Sold in the storefront'))
                        ->helperText(__('Off: nothing is ordered under it any more, and the domains customers have aren’t renewed either'))
                        ->default(true),
                    Toggle::make('new_registrations')
                        ->label(__('New registrations'))
                        ->helperText(__('Off for an ending whose registry gives out no new names, such as .ovh. Renewals and transfers go on'))
                        ->default(true),
                    TagsInput::make('allowed_years')
                        ->label(__('Registration periods (years)'))
                        ->placeholder('1')
                        ->required()
                        ->helperText(__('Press enter after each period'))
                        ->dehydrateStateUsing(fn (mixed $state): array => self::years($state)),
                ])
                ->columns(2),
            Section::make(__('Registry rules'))
                ->schema([
                    Toggle::make('supports_idn')
                        ->label(__('Allows international characters')),
                    TextInput::make('idn_characters')
                        ->label(__('Extra characters allowed'))
                        ->maxLength(255)
                        ->helperText(__('e.g. åäö')),
                    Select::make('supports_dnssec')
                        ->label(__('Supports DNSSEC'))
                        ->boolean(__('Yes'), __('No'), __('Not so far'))
                        ->helperText(__('“Not so far”: for endings sold through Dynadot, the app looks every night whether the registry signs its zone by now. “No” stays until somebody changes it.')),
                    TextInput::make('grace_period_days')
                        ->label(__('Grace period (days)'))
                        ->integer()
                        ->minValue(0)
                        ->maxValue(365),
                    TextInput::make('redemption_period_days')
                        ->label(__('Redemption period (days)'))
                        ->integer()
                        ->minValue(0)
                        ->maxValue(365),
                ])
                ->columns(2),
        ]);
    }

    /**
     * @return list<int>
     */
    private static function years(mixed $state): array
    {
        $years = [];

        foreach (is_array($state) ? $state : [] as $value) {
            if (is_numeric($value) && (int) $value >= 1 && (int) $value <= 10) {
                $years[] = (int) $value;
            }
        }

        sort($years);

        return array_values(array_unique($years));
    }
}
