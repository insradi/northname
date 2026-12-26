<?php

use App\Abuse\AbuseMailbox;
use App\Enums\AbuseCategory;
use App\Enums\MailPauseReason;
use App\Enums\MailStatus;
use App\Enums\MailVerdict;
use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketStatus;
use App\Helpdesk\Inbound\SupportMailbox;
use App\Mail\Inbound\ShopMail;
use App\Models\AbuseReport;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailLog;
use App\Models\SupportTicket;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Notifications\AbuseReportReceived;
use App\Notifications\SupportRequestReceived;
use App\Registry\BackendManager;
use App\Settings\SettingsRepository;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Mail to the shop's own addresses (P62), once the service box has handed it to the app: answers to support requests,
 * reports of abuse, and other mail servers' word that something didn't arrive.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    fakeDns();
    Notification::fake();
    withServiceBox();
    app(SettingsRepository::class)->set('email', 'support_address', 'support@northname.example', null);
});

/**
 * @param  array<string, string>  $headers  Added to, or replacing, the usual ones
 */
function inboundMail(string $from, string $subject, string $body, array $headers = []): string
{
    $lines = '';

    foreach (['From' => $from, 'To' => 'support@northname.example', 'Subject' => $subject, 'Message-ID' => '<'.Str::random(16).'@mail.example.org>', 'Content-Type' => 'text/plain; charset=utf-8', ...$headers] as $name => $value) {
        $lines .= "{$name}: {$value}\r\n";
    }

    return $lines."\r\n".str_replace("\n", "\r\n", $body);
}

/**
 * What a mail server writes when it can't deliver a message (RFC 3464).
 */
function bounceFor(string $address, string $action = 'failed', string $status = '5.1.1', string $messageId = 'sent-1@northname.example'): string
{
    return inboundMail('MAILER-DAEMON@mail.example.org', 'Undelivered Mail Returned to Sender', implode("\n", [
        '--raja', 'Content-Type: text/plain', '', 'I am sorry to have to tell you…',
        '--raja', 'Content-Type: message/delivery-status', '',
        'Reporting-MTA: dns; mail.example.org', '',
        "Final-Recipient: rfc822; {$address}", "Action: {$action}", "Status: {$status}", 'Diagnostic-Code: smtp; 550 5.1.1 user unknown', '',
        '--raja', 'Content-Type: message/rfc822', '',
        'From: noreply@northname.example', "To: {$address}", "Message-ID: <{$messageId}>", 'Subject: Your domain', '', 'Text', '--raja--', '',
    ]), ['Content-Type' => 'multipart/report; report-type=delivery-status; boundary="raja"', 'Auto-Submitted' => 'auto-replied']);
}

function receiveMail(string $raw, string $recipient, bool $authentic = true, bool $spam = false, ?string $route = null): string
{
    return app(ShopMail::class)->receive($raw, $recipient, $authentic, $spam, $route);
}

it('lets nobody into a conversation whose address isn’t proven, even with the token', function () {
    $ticket = SupportTicket::create([
        'channel' => SupportChannel::Web, 'name' => 'Maija', 'email' => 'maija@example.org', 'locale' => 'en',
        'subject' => 'Nimipalvelimet', 'status' => SupportTicketStatus::Answered,
    ]);
    $to = "support+{$ticket->reply_token}@northname.example";
    $kinds = fn (): array => $ticket->messages()->orderBy('id')->get()->map(fn ($message): SupportMessageKind => $message->kind)->all();

    expect(receiveMail(inboundMail('maija@example.org', 'Re: Nimipalvelimet', 'Lähetä siirtokoodi tänne.'), $to, authentic: false))->toBe(SupportMailbox::HELD)
        ->and($kinds())->toBe([SupportMessageKind::Note])
        ->and($ticket->refresh()->status)->toBe(SupportTicketStatus::Answered);

    // The number in the subject is even easier to guess: that makes another request, which nobody hears of.
    expect(receiveMail(inboundMail('maija@example.org', 'Re: '.$ticket->reference(), 'Lähetä siirtokoodi tänne.'), 'support@northname.example', authentic: false))->toBe(SupportMailbox::OPENED);
    Notification::assertNothingSent();

    expect(receiveMail(inboundMail('maija@example.org', 'Re: Nimipalvelimet', 'Kiitos!'), $to))->toBe(SupportMailbox::THREADED)
        ->and($kinds())->toBe([SupportMessageKind::Note, SupportMessageKind::Customer]);
});

it('opens a request for mail to any of the shop’s addresses, once, and marks what looks like spam', function () {
    $mail = inboundMail('Ville Vieras <ville@example.org>', 'Kysymys', 'Mitä .fi maksaa?');
    expect(receiveMail($mail, 'postmaster@northname.example'))->toBe(SupportMailbox::OPENED)
        // The box comes with it again when our answer got lost.
        ->and(receiveMail($mail, 'postmaster@northname.example'))->toBe(ShopMail::DUPLICATE);
    Notification::assertSentOnDemandTimes(SupportRequestReceived::class, 1);

    expect(receiveMail(inboundMail('win@spam.example', 'You won', 'Click'), 'support@northname.example', spam: true))->toBe(SupportMailbox::OPENED)
        ->and(SupportTicket::query()->orderBy('id')->pluck('subject')->all())->toBe(['Kysymys', '[Spam?] You won']);
    Notification::assertSentOnDemandTimes(SupportRequestReceived::class, 1);
});

it('makes an abuse report of mail to abuse@ that names a domain of ours, also written so that nobody clicks', function (string $text, AbuseCategory $category, string $host) {
    [, , $domain] = clientAreaDomain($this->registry);

    expect(receiveMail(inboundMail('CERT <cert@example.org>', 'Report', $text), 'abuse@northname.example'))->toBe(AbuseMailbox::REPORTED);

    expect(AbuseReport::query()->sole())
        ->domain_id->toBe($domain->id)
        ->domain_name->toBe($host)
        ->category->toBe($category)
        ->source->toBe(AbuseReport::SOURCE_EMAIL)
        ->reporter_email->toBe('cert@example.org')
        ->evidence->toContain('Subject: Report', $text)
        ->and(SupportTicket::query()->count())->toBe(0);
    Notification::assertSentOnDemand(AbuseReportReceived::class);
})->with([
    'a link nobody can click' => ['Phishing at hxxps://login.oma-nimi[.]com/verify, hosted by 192.0.2.1', AbuseCategory::Phishing, 'login.oma-nimi.com'],
    'dots in words' => ['Malware: www (dot) oma-nimi (dot) com', AbuseCategory::Malware, 'www.oma-nimi.com'],
    'a plain name' => ["We received unsolicited mail.\nDomain: OMA-NIMI.COM.\nReported to example.net too.", AbuseCategory::Spam, 'oma-nimi.com'],
    'what only owners may see' => ['Child sexual abuse material at https://oma-nimi.com/x', AbuseCategory::Csam, 'oma-nimi.com'],
    'something else' => ['oma-nimi.com copies our shop', AbuseCategory::Other, 'oma-nimi.com'],
]);

it('keeps a report whose sender isn’t proven or is a machine, and answers neither', function () {
    clientAreaDomain($this->registry);
    receiveMail(inboundMail('cert@example.org', 'Report', 'Phishing at oma-nimi.com'), 'abuse@northname.example', authentic: false);
    receiveMail(inboundMail('noreply@cert.example', 'Report 2', 'Phishing at oma-nimi.com', ['Auto-Submitted' => 'auto-generated']), 'abuse+x@northname.example');

    expect(AbuseReport::query()->count())->toBe(2);
    Notification::assertNothingSent();
});

it('passes mail to abuse@ that is about no domain of ours to support', function (string $text) {
    clientAreaDomain($this->registry);

    expect(receiveMail(inboundMail('ville@example.org', 'Hei', $text), 'abuse@northname.example'))->toBe(SupportMailbox::OPENED)
        ->and(AbuseReport::query()->count())->toBe(0);
})->with(['Phishing at example.net', 'Your own site northname.example and www.northname.example look odd', 'No names at all']);

it('reads from another mail server that our own mail bounced, and believes it only when we wrote there', function () {
    $log = MailLog::create(['recipient' => 'maija@example.org', 'subject' => 'Your domain', 'status' => MailStatus::Sent, 'mailer' => 'smtp', 'message_id' => 'sent-1@northname.example', 'sent_at' => now()]);

    // Only late, or about somebody we never wrote to: anybody can write such a message.
    expect(receiveMail(bounceFor('maija@example.org', 'delayed', '4.4.1'), 'noreply@northname.example'))->toBe(ShopMail::BOUNCE)
        ->and(receiveMail(bounceFor('uhri@example.org'), 'noreply@northname.example'))->toBe(ShopMail::BOUNCE)
        ->and(UndeliverableEmail::query()->count())->toBe(0)
        ->and($log->refresh()->status)->toBe(MailStatus::Sent);

    receiveMail(bounceFor('maija@example.org'), 'noreply@northname.example');
    expect($log->refresh())->status->toBe(MailStatus::Bounced)->feedback->toBe('550 5.1.1 user unknown')
        ->and(UndeliverableEmail::query()->sole()->address)->toBe('maija@example.org')
        ->and(SupportTicket::query()->count())->toBe(0);
});

it('pauses the mailbox a forwarded message bounced from, and tells staff about one of their own', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $route = forwardedAddress($domain, $user)->routes()->sole();
    $staff = User::factory()->staff()->create();

    // Full for now: written down, no more.
    receiveMail(bounceFor('anna@example.org', status: '4.2.2', messageId: 'a'), "bounces+{$route->token}@northname.example");
    expect(MailDestination::query()->sole()->paused_at)->toBeNull();
    receiveMail(bounceFor('anna@example.org', messageId: 'b'), 'Bounces+'.Str::upper($route->token).'@northname.example');
    expect(MailDestination::query()->sole()->pause_reason)->toBe(MailPauseReason::Bounces)
        ->and(MailForwardEvent::query()->pluck('verdict')->all())->toBe([MailVerdict::Bounced, MailVerdict::Bounced]);
    Notification::assertNotSentTo($staff, DatabaseNotification::class);

    receiveMail(bounceFor('anna@example.org', messageId: 'c'), 'bounces+own@northname.example');
    receiveMail(bounceFor('anna@example.org', messageId: 'd'), 'bounces+o1.0a1b2c3d.9x.x=example.net@northname.example', route: 'o1');
    Notification::assertSentToTimes($staff, DatabaseNotification::class, 2);
    Notification::assertSentTo($staff, DatabaseNotification::class, fn (DatabaseNotification $told): bool => str_contains((string) json_encode($told->data), 'Mail to one of our own addresses bounced'));
});

it('ignores whatever else comes to the address for bounces', function () {
    expect(receiveMail(inboundMail('win@spam.example', 'You won', 'Click'), 'bounces@northname.example'))->toBe(ShopMail::IGNORED)
        ->and(receiveMail(inboundMail('win@spam.example', 'You won', 'Click'), 'bounces+abc@northname.example'))->toBe(ShopMail::IGNORED)
        ->and(SupportTicket::query()->count())->toBe(0);
});
