<?php

namespace App\Filament\Resources\BankStatements\Actions;

use App\Models\User;
use App\Payments\Bank\BankImport;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * Uploading a camt.053 file from the bank (P36). Every incoming line whose reference matches an open bank-transfer
 * payment request is recorded exactly as staff recording it by hand would; the rest wait under "Bank lines".
 */
class ImportBankStatement
{
    public static function make(): Action
    {
        return Action::make('importBankStatement')
            ->label(__('Import camt.053'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->modalDescription(__('The bank statement file from your online bank. Payments are matched on the RF reference, and the same file cannot be imported twice.'))
            ->schema([
                FileUpload::make('file')
                    ->label(__('Statement file'))
                    ->required()
                    ->acceptedFileTypes(['text/xml', 'application/xml', 'application/octet-stream'])
                    ->maxSize(8192)
                    ->storeFiles(false),
            ])
            ->action(function (array $data): void {
                /** @var array{file?: mixed} $data */
                $file = $data['file'] ?? null;
                $file = is_array($file) ? reset($file) : $file;

                if (! $file instanceof TemporaryUploadedFile) {
                    Notification::make()->danger()->title(__('No file was uploaded.'))->send();

                    return;
                }

                try {
                    $statement = app(BankImport::class)->import($file->get(), $file->getClientOriginalName(), self::staff());
                } catch (RuntimeException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__(':lines line(s) imported, :booked booked, :waiting still to place.', [
                        'lines' => $statement->entry_count,
                        'booked' => $statement->matched_count,
                        'waiting' => $statement->unmatched_count,
                    ]))
                    ->send();
            });
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
