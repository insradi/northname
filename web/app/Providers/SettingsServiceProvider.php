<?php

namespace App\Providers;

use App\Demo\Demo;
use App\Demo\DemoMailbox;
use App\Mail\DeliveryRules;
use App\Mail\GuardedTransport;
use App\Mail\MailContext;
use App\Mail\MailRecorder;
use App\Settings\Groups\EmailSettings;
use App\Settings\SettingsRepository;
use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;

class SettingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SettingsRepository::class);
        $this->app->singleton(MailContext::class);
    }

    public function boot(): void
    {
        // What .env chose: the log on the servers, the array transport in tests. It stays underneath unless Settings →
        // Email turns SMTP on.
        $fallback = (string) config('mail.default');

        // Apply mail settings when the mail manager is first used, NOT during boot: `artisan config:cache`
        // boots providers and writes the resulting config to disk, which would put the SMTP password in a file.
        $this->app->resolving('mail.manager', function (MailManager $manager) use ($fallback): void {
            $email = $this->app->make(EmailSettings::class);
            $inner = $fallback === 'northname' ? 'log' : $fallback;

            config([
                'mail.from.address' => $email->value('from_address'),
                'mail.from.name' => $email->fromName(),
            ]);

            $replyTo = $email->replyTo();

            if ($replyTo !== null) {
                config(['mail.reply_to' => ['address' => $replyTo, 'name' => $email->fromName()]]);
            }

            if ($email->mailer() === 'smtp' && filled($email->value('smtp_host'))) {
                config([
                    'mail.mailers.smtp.host' => $email->smtpHost(),
                    'mail.mailers.smtp.port' => $email->smtpPort(),
                    'mail.mailers.smtp.username' => $email->smtpUsername(),
                    'mail.mailers.smtp.password' => $email->smtpPassword(),
                    'mail.mailers.smtp.scheme' => $email->smtpEncryption() === 'ssl' ? 'smtps' : 'smtp',
                ]);
                $inner = 'smtp';
            }

            // A demo sends nothing (P76), whatever Settings → Email says: its emails stay in its own mailbox.
            if (Demo::on()) {
                $manager->extend('demo', fn (): DemoMailbox => new DemoMailbox);
                config(['mail.mailers.demo' => ['transport' => 'demo']]);
                $inner = 'demo';
            }

            // Every email goes through GuardedTransport (P44): it keeps the mail log and holds what staging mustn't
            // deliver, with the real transport underneath.
            $manager->extend('northname', fn (array $config): GuardedTransport => new GuardedTransport(
                $manager->mailer((string) ($config['inner'] ?? 'log'))->getSymfonyTransport(),
                (string) ($config['inner'] ?? 'log'),
                $this->app->make(MailRecorder::class),
                $this->app->make(DeliveryRules::class),
                $this->app->make(MailContext::class),
            ));

            config([
                'mail.default' => 'northname',
                'mail.mailers.northname' => ['transport' => 'northname', 'inner' => $inner],
            ]);
        });
    }
}
