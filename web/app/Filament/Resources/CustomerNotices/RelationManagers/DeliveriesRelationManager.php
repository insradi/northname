<?php

namespace App\Filament\Resources\CustomerNotices\RelationManagers;

use App\Filament\Resources\Accounts\AccountResource;
use App\Models\CustomerNoticeDelivery;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which account was told a notice, at which address, and what became of the email (P56): the record of having told each customer.
 */
class DeliveriesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveries';

    protected static ?string $title = 'Accounts told';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['account.contacts', 'user', 'mailLog', 'sameAs.mailLog']))
            ->columns([
                TextColumn::make('account.name')
                    ->label('Account')
                    ->searchable()
                    ->url(fn (CustomerNoticeDelivery $record): ?string => $record->account === null ? null : AccountResource::getUrl('view', ['record' => $record->account])),
                TextColumn::make('email')->searchable()->placeholder('Removed with the person’s data'),
                TextColumn::make('who')->state(fn (CustomerNoticeDelivery $record): string => match (true) {
                    $record->user !== null => $record->user->name,
                    $record->user_id === null && $record->email !== null => 'Holder of a domain',
                    default => '-',
                }),
                TextColumn::make('locale')->label('Language'),
                TextColumn::make('sent_at')
                    ->label('Sent')
                    ->state(fn (CustomerNoticeDelivery $record): mixed => ($record->sameAs ?? $record)->sent_at)
                    ->dateTime()
                    ->placeholder('Not yet')
                    ->description(fn (CustomerNoticeDelivery $record): ?string => $record->same_as_id === null ? null : 'One email for several accounts'),
                TextColumn::make('mail')->label('Email')->state(fn (CustomerNoticeDelivery $record): mixed => $record->mailStatus())->badge()->placeholder('-'),
                TextColumn::make('trouble')->state(fn (CustomerNoticeDelivery $record): ?string => $record->trouble())->placeholder('-')->color('danger')->wrap(),
                TextColumn::make('phone')->state(fn (CustomerNoticeDelivery $record): ?string => $record->account?->contacts->first()?->phone)->placeholder('-')->toggleable(),
            ])
            ->defaultSort('id')
            ->filters([
                Filter::make('trouble')
                    ->label('It didn’t reach them')
                    ->query(fn (Builder $query): Builder => CustomerNoticeDelivery::troubled($query)),
            ]);
    }
}
