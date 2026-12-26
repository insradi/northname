<?php

use App\Enums\MailStatus;
use App\Filament\Pages\Settings\ManageEmailSettings;
use App\Mail\SmtpProbe;
use App\Models\AuditLog;
use App\Models\MailLog;
use App\Models\User;
use App\Notifications\DomainReady;
use App\Notifications\TestEmail;
use App\Settings\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Livewire\Livewire;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/*
 * P44: every email goes through GuardedTransport, which keeps the mail log and holds what staging mustn't deliver.
 * In tests the array transport is underneath, as MAIL_MAILER in phpunit.xml says.
 */

/**
 * @return list<SentMessage> What reached the array transport
 */
function deliveredEmails(): array
{
    return array_values(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all());
}

/**
 * Puts another transport underneath GuardedTransport, as Settings → Email would.
 */
function mailThrough(string $name, ?Closure $transport = null): void
{
    $manager = app('mail.manager');

    if ($transport !== null) {
        $manager->extend($name, $transport);
        config(["mail.mailers.{$name}" => ['transport' => $name]]);
    }

    config(['mail.mailers.northname.inner' => $name]);
    $manager->purge('northname');
}

it('logs every email it sends, with its template and the language it went out in', function () {
    $user = User::factory()->create(['locale' => 'fi']);

    $user->notify(new DomainReady('esimerkki.fi', 'register', '2027-09-29'));

    $log = MailLog::query()->sole();

    expect($log->status)->toBe(MailStatus::Sent)
        ->and($log->recipient)->toBe(mb_strtolower($user->email))
        ->and($log->getAttribute('user_id'))->toBe($user->id)
        ->and($log->notification)->toBe(DomainReady::class)
        ->and($log->template())->toBe('DomainReady')
        ->and($log->locale)->toBe('fi')
        ->and($log->mailer)->toBe('array')
        ->and($log->subject)->toContain('esimerkki.fi')
        ->and($log->message_id)->not->toBeNull()
        ->and($log->sent_at)->not->toBeNull()
        ->and(deliveredEmails())->toHaveCount(1);
});

it('holds email on staging unless the address is on the list, and always sends the test email', function () {
    app()->instance('env', 'staging');
    $user = User::factory()->create(['email' => 'asiakas@example.test']);

    // Nothing on the list: nothing leaves staging.
    $user->notify(new DomainReady('esimerkki.fi', 'register'));

    expect(MailLog::query()->sole()->status)->toBe(MailStatus::Held)
        ->and(deliveredEmails())->toHaveCount(0);

    app(SettingsRepository::class)->set('email', 'deliver_only_to', "kaisa@example.org\n@example.test", null);
    $user->notify(new DomainReady('esimerkki.fi', 'renew'));
    User::factory()->create(['email' => 'muu@example.net'])->notify(new DomainReady('esimerkki.fi', 'renew'));
    (new AnonymousNotifiable)->route('mail', 'someone@elsewhere.test')->notifyNow(new TestEmail('Kaisa', 'staging'));

    expect(MailLog::query()->orderBy('id')->pluck('status')->all())->toBe([MailStatus::Held, MailStatus::Sent, MailStatus::Held, MailStatus::Sent])
        ->and(deliveredEmails())->toHaveCount(2);
});

it('delivers to everyone in production unless a list is set', function () {
    app()->instance('env', 'production');

    User::factory()->create()->notify(new DomainReady('esimerkki.fi', 'register'));

    expect(MailLog::query()->sole()->status)->toBe(MailStatus::Sent);
});

it('records a failed send, without the account name, and lets the error reach the queue', function () {
    mailThrough('failing', fn (): TransportInterface => new class implements TransportInterface
    {
        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            throw new TransportException('Failed to authenticate on SMTP server with username "AKIAEXAMPLEKEY123" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 Authentication Credentials Invalid".".');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });

    $user = User::factory()->create();

    expect(fn () => $user->notify(new DomainReady('esimerkki.fi', 'register')))->toThrow(TransportException::class);

    $log = MailLog::query()->sole();

    expect($log->status)->toBe(MailStatus::Failed)
        ->and($log->error)->toContain('535 Authentication Credentials Invalid')
        ->and($log->error)->not->toContain('AKIAEXAMPLEKEY123')
        ->and($log->sent_at)->toBeNull();
});

it('only writes to the log when delivery is set to the log', function () {
    mailThrough('log');

    User::factory()->create()->notify(new DomainReady('esimerkki.fi', 'register'));

    $log = MailLog::query()->sole();

    expect($log->status)->toBe(MailStatus::Logged)
        ->and($log->mailer)->toBe('log');
});

it('sends replies to the reply-to address in the settings', function () {
    app(SettingsRepository::class)->set('email', 'reply_to', 'tuki@example.org', null);
    // The mailer is set up when first used; start again so it reads the new setting.
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');
    app()->forgetInstance(ChannelManager::class);

    User::factory()->create()->notify(new DomainReady('esimerkki.fi', 'register'));

    $email = deliveredEmails()[0]->getOriginalMessage();

    expect($email->getReplyTo()[0]->getAddress())->toBe('tuki@example.org')
        ->and($email->getFrom()[0]->getAddress())->toBe('noreply@northname.example');
});

it('lets staff send a test email in any language, and test the SMTP connection without sending', function () {
    $staff = User::factory()->staff()->withAppAuthentication()->create(['email' => 'staff@example.org']);
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    // The array transport is underneath until SMTP is set up below.
    Livewire::test(ManageEmailSettings::class)
        ->callAction('sendTestEmail', ['address' => 'Kaisa@Example.org', 'locale' => 'sv'])
        ->assertNotified('Test email sent');

    $log = MailLog::query()->sole();

    expect($log->recipient)->toBe('kaisa@example.org')
        ->and($log->notification)->toBe(TestEmail::class)
        ->and($log->locale)->toBe('sv')
        ->and($log->subject)->toBe('Testmejl från Northname')
        ->and($log->status)->toBe(MailStatus::Sent)
        ->and(AuditLog::query()->where('event', 'mail.test_sent')->where('user_id', $staff->id)->exists())->toBeTrue();

    // Log only: nothing to connect to.
    Livewire::test(ManageEmailSettings::class)->callAction('testConnection')->assertNotified('Connection test');

    $settings = app(SettingsRepository::class);
    $settings->set('email', 'mailer', 'smtp', null);
    $settings->set('email', 'smtp_host', 'email-smtp.eu-north-1.amazonaws.com', null);
    $probe = new class extends SmtpProbe
    {
        /** @var list<array<int, mixed>> */
        public array $calls = [];

        public function check(string $host, int $port, string $encryption, ?string $username, ?string $password, int $timeout = 15): array
        {
            $this->calls[] = [$host, $port, $encryption];

            return ['Connected to '.$host.':'.$port.'.', 'TLS started, certificate verified.', 'Signed in.'];
        }
    };
    app()->instance(SmtpProbe::class, $probe);

    Livewire::test(ManageEmailSettings::class)->callAction('testConnection')->assertNotified('Connection test');

    // Connecting sends nothing.
    expect($probe->calls)->toBe([['email-smtp.eu-north-1.amazonaws.com', 587, 'tls']])
        ->and(MailLog::query()->count())->toBe(1);
});

it('shows staff the mail log, and nobody else', function () {
    $user = User::factory()->create(['email' => 'nakyy@example.org']);
    $user->notify(new DomainReady('esimerkki.fi', 'register'));

    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create())
        ->get('/admin/mail-log')
        ->assertOk()
        ->assertSee('nakyy@example.org')
        ->assertSee('DomainReady');

    $this->actingAs($user)->get('/admin/mail-log')->assertForbidden();
});
