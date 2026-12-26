<?php

namespace App\Filament\Pages\Settings;

use App\Enums\MailStatus;
use App\Mail\MailRecorder;
use App\Mail\SmtpProbe;
use App\Models\MailLog;
use App\Notifications\TestEmail;
use App\Settings\Groups\EmailSettings;
use App\Support\Audit;
use App\Support\Localization\Locales;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Throwable;

class ManageEmailSettings extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'settings/email';

    protected static function group(): string
    {
        return EmailSettings::class;
    }

    /**
     * Connects to the SMTP server, starts TLS and signs in (P44). Nothing is sent.
     */
    protected function testConnection(): void
    {
        $email = app(EmailSettings::class);
        $notification = Notification::make()->title(__('Connection test'))->persistent();

        if ($email->mailer() !== 'smtp') {
            $notification->warning()->body('Delivery is set to the log only, so no email leaves this server. Choose "Send through SMTP" and save first.')->send();

            return;
        }

        try {
            $steps = app(SmtpProbe::class)->check($email->smtpHost(), $email->smtpPort(), $email->smtpEncryption(), $email->smtpUsername(), $email->smtpPassword());
        } catch (RuntimeException $exception) {
            $notification->danger()->body($exception->getMessage())->send();

            return;
        }

        $notification->success()->body(implode(' ', $steps).' Nothing was sent.')->send();
    }

    /**
     * @return list<Action>
     */
    protected function extraHeaderActions(): array
    {
        return [$this->sendTestEmailAction()];
    }

    /**
     * Queue workers keep the mail settings they started with; this has them pick up the new ones after their job.
     */
    protected function afterSave(array $changed): void
    {
        Artisan::call('queue:restart');
    }

    private function sendTestEmailAction(): Action
    {
        return Action::make('sendTestEmail')
            ->label(__('Send a test email'))
            ->color('gray')
            ->modalDescription('Sent at once through the delivery set here, to the address you give, even on staging. It is kept in the mail log like any other email.')
            ->schema([
                TextInput::make('address')
                    ->label(__('To'))
                    ->email()
                    ->required()
                    ->default(fn (): string => $this->staff()->email),
                Select::make('locale')
                    ->label(__('Language'))
                    ->options(array_combine(Locales::codes(), array_map(Locales::name(...), Locales::codes())))
                    ->default(Locales::default())
                    ->required(),
            ])
            ->action(function (array $data): void {
                $staff = $this->staff();
                $address = mb_strtolower(trim((string) ($data['address'] ?? '')));
                $locale = Locales::supportedOrNull($data['locale'] ?? null) ?? Locales::default();

                try {
                    (new AnonymousNotifiable)
                        ->route('mail', $address)
                        ->notifyNow((new TestEmail($staff->name, (string) app()->environment()))->locale($locale));
                } catch (Throwable $error) {
                    Notification::make()->danger()->title(__('The test email was not sent'))->body(MailRecorder::safeError($error))->persistent()->send();

                    return;
                }

                Audit::record('mail.test_sent', $staff, ['to' => $address, 'locale' => $locale]);
                $log = MailLog::query()->where('recipient', $address)->latest('id')->first();
                $body = 'See Email → Mail log.';

                if ($log !== null && $log->status === MailStatus::Logged) {
                    $body = 'Delivery is set to the log only: it was written to the log, not sent.';
                } elseif ($log !== null && $log->status === MailStatus::Sent) {
                    $body = 'Handed to '.$log->mailer.($log->message_id === null ? '.' : ', message ID '.$log->message_id.'.').' Bounces and deliveries show in Email → Mail log.';
                }

                Notification::make()->success()->title(__('Test email sent'))->body($body)->persistent()->send();
            });
    }
}
