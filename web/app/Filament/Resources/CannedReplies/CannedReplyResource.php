<?php

namespace App\Filament\Resources\CannedReplies;

use App\Filament\Resources\CannedReplies\Pages\ManageCannedReplies;
use App\Models\CannedReply;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Admin → Support → Canned replies (P58): ready answers in English, Finnish and Swedish. Staff pick one when
 * answering and edit it before sending. Who may change them: CannedReplyPolicy (the staff who answer customers).
 */
class CannedReplyResource extends Resource
{
    protected static ?string $model = CannedReply::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static ?string $slug = 'canned-replies';

    protected static ?string $navigationLabel = 'Canned replies';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Support';
    }

    public static function getModelLabel(): string
    {
        return 'canned reply';
    }

    public static function form(Schema $schema): Schema
    {
        $placeholders = 'Filled in when used: {name} (the customer’s name), {reference} (the request number), {domain}.';

        return $schema->components([
            TextInput::make('title')->required()->maxLength(100)->helperText('Only staff see it.'),
            Toggle::make('is_active')->label('Offered when answering')->default(true),
            Textarea::make('body_en')->label('English')->required()->rows(8)->maxLength(10000)->helperText($placeholders)->columnSpanFull(),
            Textarea::make('body_fi')->label('Finnish')->required()->rows(8)->maxLength(10000)->columnSpanFull(),
            Textarea::make('body_sv')->label('Swedish')->required()->rows(8)->maxLength(10000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->wrap(),
                TextColumn::make('body_en')->label('English')->limit(80)->wrap(),
                IconColumn::make('is_active')->label('Offered')->boolean(),
                TextColumn::make('updated_at')->label('Changed')->dateTime()->sortable(),
            ])
            ->defaultSort('title')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCannedReplies::route('/'),
        ];
    }
}
