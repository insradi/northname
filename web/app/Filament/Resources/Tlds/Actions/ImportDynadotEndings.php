<?php

namespace App\Filament\Resources\Tlds\Actions;

use App\Registry\Dynadot\DynadotCatalogueImport;
use App\Registry\Dynadot\DynadotPriceSync;
use App\Registry\RegistryError;
use App\Settings\MissingSettingException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Brings Dynadot's whole ending list into the catalogue from the admin (P29), and optionally prices it in the same
 * go. Nothing already in the catalogue is changed, and nothing becomes sellable until it has a markup rule.
 */
class ImportDynadotEndings
{
    public static function make(): Action
    {
        return Action::make('importDynadotEndings')
            ->label(__('Import Dynadot endings'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->modalDescription(__('Adds every ending Dynadot sells that is not here yet, active and unpriced. Endings already in the catalogue keep their settings. An ending with no markup rule shows “Price soon” and cannot be bought, so nothing goes on sale by accident.'))
            ->schema([
                Checkbox::make('sync_prices')
                    ->label(__('Fetch the wholesale costs afterwards'))
                    ->helperText(__('The same as running dynadot:sync-prices. It takes a while with hundreds of endings.'))
                    ->default(true),
            ])
            ->action(function (array $data): void {
                /** @var array{sync_prices?: mixed} $data */
                try {
                    $result = app(DynadotCatalogueImport::class)->run();
                } catch (MissingSettingException|RegistryError $exception) {
                    Notification::make()->danger()->title(__('Dynadot could not be asked'))->body($exception->getMessage())->persistent()->send();

                    return;
                }

                $body = __(':offered ending(s) offered by Dynadot: :added added, :updated filled in, :unchanged left alone.', [
                    'offered' => count($result['endings']),
                    'added' => $result['added'],
                    'updated' => $result['updated'],
                    'unchanged' => $result['unchanged'],
                ]);

                if ((bool) ($data['sync_prices'] ?? false)) {
                    try {
                        $prices = app(DynadotPriceSync::class)->run();
                        $body .= ' '.__(':endings ending(s) priced, :costs cost row(s) written.', [
                            'endings' => $prices['endings'],
                            'costs' => $prices['costs'],
                        ]);
                    } catch (MissingSettingException|RegistryError $exception) {
                        $body .= ' '.__('The costs could not be fetched: :error', ['error' => $exception->getMessage()]);
                    }
                }

                Notification::make()->success()->title(__('Endings imported'))->body($body)->persistent()->send();
            });
    }
}
