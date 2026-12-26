<?php

namespace App\Filament\Resources\RegistryOperations\Schemas;

use App\Models\RegistryOperation;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

/**
 * Request and response are stored as summaries without secrets (see RegistryOperation), so they can be shown.
 */
class RegistryOperationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('uuid')
                    ->label('Operation'),
                TextEntry::make('domain.unicode_name')
                    ->label('Domain')
                    ->placeholder('-'),
                TextEntry::make('orderItem.id')
                    ->label('Order item')
                    ->placeholder('-'),
                TextEntry::make('backend')
                    ->badge(),
                TextEntry::make('type')
                    ->badge(),
                TextEntry::make('status')
                    ->badge(),
                TextEntry::make('attempts')
                    ->numeric(),
                TextEntry::make('error_code')
                    ->placeholder('-'),
                TextEntry::make('error_message')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('request_summary')
                    ->label('Request')
                    ->state(fn (RegistryOperation $record): ?string => self::json($record->request))
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('response_summary')
                    ->label('Response')
                    ->state(fn (RegistryOperation $record): ?string => self::json($record->response))
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('available_at')
                    ->label('Next retry')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('started_at')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('finished_at')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('created_at')
                    ->dateTime(),
            ]);
    }

    private static function json(mixed $data): ?string
    {
        return $data === null ? null : (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
