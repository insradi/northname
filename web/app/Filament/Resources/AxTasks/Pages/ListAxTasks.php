<?php

namespace App\Filament\Resources\AxTasks\Pages;

use App\Enums\AxTaskStatus;
use App\Filament\Resources\AxTasks\AxTaskResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListAxTasks extends ListRecords
{
    protected static string $resource = AxTaskResource::class;

    /**
     * Waiting work first: that is what the queue is for.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'waiting' => Tab::make('Waiting')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [
                    AxTaskStatus::Open->value,
                    AxTaskStatus::InProgress->value,
                ])),
            'overdue' => Tab::make('Overdue')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereIn('status', [AxTaskStatus::Open->value, AxTaskStatus::InProgress->value])
                    ->where('due_at', '<=', now())),
            'done' => Tab::make('Done')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', AxTaskStatus::Done->value)),
            'failed' => Tab::make('Not done')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', AxTaskStatus::Failed->value)),
            'all' => Tab::make('All'),
        ];
    }
}
