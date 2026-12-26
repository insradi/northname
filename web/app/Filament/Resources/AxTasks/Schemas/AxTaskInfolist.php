<?php

namespace App\Filament\Resources\AxTasks\Schemas;

use App\Models\AxTask;
use App\Registry\Ax\AxTaskInstructions;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Everything a person needs to do the task without leaving this page: the steps, and the exact data to enter at
 * the registry. The transfer key is not here; showing it is a separate, audited action.
 */
class AxTaskInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('What to do')
                    ->schema([
                        TextEntry::make('work')
                            ->hiddenLabel()
                            ->state(fn (AxTask $record): string => app(AxTaskInstructions::class)->title($record))
                            ->weight('bold'),
                        TextEntry::make('steps')
                            ->hiddenLabel()
                            ->state(fn (AxTask $record): HtmlString => self::lines(self::numbered(app(AxTaskInstructions::class)->steps($record))))
                            ->html()
                            ->columnSpanFull(),
                    ]),
                Section::make('What to enter at the registry')
                    ->schema([
                        TextEntry::make('data')
                            ->hiddenLabel()
                            ->state(fn (AxTask $record): HtmlString => self::lines(self::block(app(AxTaskInstructions::class)->data($record))))
                            ->html()
                            ->columnSpanFull(),
                    ]),
                Section::make('Task')
                    ->schema([
                        TextEntry::make('status')
                            ->badge(),
                        TextEntry::make('assignee.name')
                            ->label('Taken by')
                            ->placeholder('-'),
                        TextEntry::make('due_at')
                            ->label('Due')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('completed_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('registryOperation.uuid')
                            ->label('Operation'),
                        TextEntry::make('registryOperation.status')
                            ->label('Operation status')
                            ->badge(),
                        TextEntry::make('reported')
                            ->label('Reported')
                            ->state(fn (AxTask $record): ?HtmlString => self::result($record) === [] ? null : self::lines(self::block(self::result($record))))
                            ->html()
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * Plain text with line breaks, safely: the values come from customer data.
     */
    private static function lines(string $text): HtmlString
    {
        return new HtmlString(nl2br(e($text)));
    }

    /**
     * @param  list<string>  $steps
     */
    private static function numbered(array $steps): string
    {
        $lines = [];

        foreach ($steps as $index => $step) {
            $lines[] = ($index + 1).'. '.$step;
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, string>  $data
     */
    private static function block(array $data): string
    {
        $lines = [];

        foreach ($data as $label => $value) {
            $lines[] = str_contains($value, "\n") ? $label.":\n".$value : $label.': '.$value;
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, string>
     */
    private static function result(AxTask $task): array
    {
        $result = $task->getAttribute('result');
        $shown = [];

        foreach (is_array($result) ? $result : [] as $key => $value) {
            if (is_scalar($value)) {
                $shown[ucfirst(str_replace('_', ' ', (string) $key))] = (string) $value;
            }
        }

        return $shown;
    }
}
