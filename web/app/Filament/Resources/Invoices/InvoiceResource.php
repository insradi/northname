<?php

namespace App\Filament\Resources\Invoices;

use App\Billing\Invoices\EInvoice;
use App\Billing\Invoices\InvoicePdf;
use App\Enums\InvoiceStatus;
use App\Enums\VatScheme;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Invoice;
use App\Models\Order;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Invoices and their credit notes (P35). Read-only by design: an issued invoice is never edited, and a correction
 * is a credit note. Staff can open the PDF exactly as the customer sees it.
 */
class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $recordTitleAttribute = 'full_number';

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('full_number')->label('Invoice'),
            TextEntry::make('account.name')->label('Account'),
            TextEntry::make('order.uuid')->label('Order')->formatStateUsing(fn (string $state): string => Order::numberFrom($state))->placeholder('-'),
            TextEntry::make('status')->badge(),
            TextEntry::make('vat_scheme')->label('VAT')->badge(),
            TextEntry::make('subtotal_cents')->label('Net')->money('EUR', divideBy: 100),
            TextEntry::make('vat_cents')->label('VAT amount')->money('EUR', divideBy: 100),
            TextEntry::make('total_cents')->label('Total')->money('EUR', divideBy: 100),
            TextEntry::make('issued_at')->dateTime(),
            TextEntry::make('locale')->label('Language'),
            RepeatableEntry::make('lines')
                ->schema([
                    TextEntry::make('description'),
                    TextEntry::make('unit_price_cents')->label('Net')->money('EUR', divideBy: 100),
                    TextEntry::make('vat_cents')->label('VAT')->money('EUR', divideBy: 100),
                    TextEntry::make('total_cents')->label('Total')->money('EUR', divideBy: 100),
                ])
                ->columns(4)
                ->columnSpanFull(),
            RepeatableEntry::make('creditNotes')
                ->label('Credit notes')
                ->schema([
                    TextEntry::make('full_number'),
                    TextEntry::make('amount_cents')->label('Net')->money('EUR', divideBy: 100),
                    TextEntry::make('vat_cents')->label('VAT')->money('EUR', divideBy: 100),
                    TextEntry::make('reason'),
                    TextEntry::make('issued_at')->dateTime(),
                ])
                ->columns(5)
                ->columnSpanFull()
                ->placeholder('None'),
            // The VAT evidence is why a rate was used; it may be asked about years later.
            TextEntry::make('vat_evidence')
                ->label('VAT evidence')
                ->state(fn (Invoice $record): string => json_encode($record->vat_evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '-')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('full_number')->label('Invoice')->searchable(),
                TextColumn::make('account.name')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('vat_scheme')->label('VAT')->badge(),
                TextColumn::make('total_cents')->label('Total')->money('EUR', divideBy: 100)->sortable(),
                TextColumn::make('issued_at')->dateTime()->sortable(),
            ])
            ->defaultSort('issued_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(InvoiceStatus::class),
                SelectFilter::make('vat_scheme')->label('VAT scheme')->options(VatScheme::class),
            ])
            ->recordActions([
                ViewAction::make(),
                self::pdf(),
                ...self::eInvoices(),
            ]);
    }

    /**
     * The machine-readable copies, shown only while e-invoicing is switched on (off by default,
     * and nothing about it is shown then).
     *
     * @return list<Action>
     */
    public static function eInvoices(): array
    {
        return [
            self::eInvoice(EInvoice::FINVOICE, 'Finvoice'),
            self::eInvoice(EInvoice::PEPPOL, 'Peppol'),
        ];
    }

    private static function eInvoice(string $format, string $label): Action
    {
        return Action::make('einvoice_'.$format)
            ->label($label)
            ->icon(Heroicon::OutlinedCodeBracket)
            ->visible(fn (): bool => app(EInvoice::class)->enabled())
            ->action(function (Invoice $record) use ($format): StreamedResponse {
                $eInvoice = app(EInvoice::class);
                $xml = $eInvoice->render($record, $format);

                return response()->streamDownload(
                    fn () => print $xml,
                    $eInvoice->fileName($record, $format),
                    ['Content-Type' => 'application/xml'],
                );
            });
    }

    /**
     * The PDF exactly as the customer gets it.
     */
    public static function pdf(): Action
    {
        return Action::make('pdf')
            ->label('PDF')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->action(function (Invoice $record): StreamedResponse {
                $pdf = app(InvoicePdf::class);

                return response()->streamDownload(
                    fn () => print $pdf->render($record),
                    $pdf->fileName($record),
                    ['Content-Type' => 'application/pdf'],
                );
            });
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
            'index' => ListInvoices::route('/'),
            'view' => ViewInvoice::route('/{record}'),
        ];
    }
}
