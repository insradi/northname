<?php

use App\Enums\MailPauseReason;
use App\Enums\MailVerdict;
use App\MailForwarding\ForwardLog;
use App\Models\MailDestination;
use App\Models\MailForwardEvent;
use App\Models\MailRoute;
use App\Models\SupportTicket;
use App\Registry\BackendManager;
use App\ServiceBox\BoxConfiguration;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Northname\ServiceBox\Agent;
use Northname\ServiceBox\Message;
use Northname\ServiceBox\NotNow;
use Northname\ServiceBox\Refused;
use Northname\ServiceBox\Verdict;
use Symfony\Component\Process\Process;
use Tests\Support\FakeBoxMachine;
use Tests\Support\FakeRelay;

/*
 * Email forwarding on the service box (P62): the files the app makes for it, and service-box/mail.php, which Postfix
 * starts for every message, run as it is. Postfix, Rspamd and the outgoing mail server are played here, except in the
 * test that speaks SMTP over TLS with a server of its own.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    fakeDns();
    Notification::fake();
    withServiceBox();
    mailSettings('email', ['mailer' => 'smtp', 'smtp_host' => 'smtp.example.net', 'smtp_username' => 'shop', 'smtp_password' => 'geheim/+=x']);
    $this->box = new FakeBoxMachine($this);
    $this->relay = new FakeRelay;
});

afterEach(fn () => File::deleteDirectory($this->box->folder));

/** @param array<string, mixed> $values */
function mailSettings(string $group, array $values): void
{
    foreach ($values as $key => $value) {
        app(SettingsRepository::class)->set($group, $key, $value, null);
    }
}

/** @return array<string, string> */
function mailBundle(string $agent = Agent::VERSION): array
{
    return app(BoxConfiguration::class)->bundle($agent)['files'];
}

/**
 * A message as Postfix hands it over: with the lines of a file, and what the spam filter put on top.
 *
 * @param  array<string, string>  $headers  Added to, or replacing, the usual ones; empty ones are left out
 * @return resource
 */
function mailStream(array $headers = [], string $body = "Hei,\n\nterveisin Päivi\n")
{
    $lines = '';

    foreach ([
        'Authentication-Results' => "mx1.northname.example;\n\tdkim=pass header.d=example.net header.s=s1 header.b=abc;\n\tspf=pass (mx1.northname.example: domain of paivi@example.net designates 192.0.2.9 as permitted sender) smtp.mailfrom=paivi@example.net;\n\tdmarc=pass (policy=reject) header.from=example.net",
        'X-Spam-Status' => 'No, score=1.20',
        'From' => 'Päivi "P" Virtanen <paivi@example.net>',
        'To' => 'info@oma-nimi.com',
        'Subject' => 'Tarjous',
        'Date' => 'Wed, 23 Dec 2026 10:00:00 +0200',
        'Message-ID' => '<alku@example.net>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=utf-8',
        ...$headers,
    ] as $name => $value) {
        $lines .= $value === '' ? '' : "{$name}: {$value}\n";
    }

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, "{$lines}\n{$body}");
    rewind($stream);

    return $stream;
}

/**
 * A domain with a forwarded address, and the box running on that configuration.
 */
function forwardedRoute(string $name = 'info', string $mailboxes = 'anna@example.org'): MailRoute
{
    [$user, , $domain] = northnameDnsDomain(test()->registry);
    $alias = forwardedAddress($domain, $user, $name, $mailboxes);
    test()->box->agent()->sync();

    return $alias->routes()->firstOrFail();
}

function decodedHeader(?string $value): string
{
    return (string) iconv_mime_decode((string) $value, 0, 'UTF-8');
}

it('takes mail for the shop’s own addresses: what the app reads itself, and what goes to its people', function () {
    mailSettings('email', ['support_address' => 'apua@northname.example']);
    mailSettings('forwarding', ['own_addresses' => "Anna anna@example.org, anna@example.net\nsupport someone@example.org"]);
    $files = mailBundle();

    expect($files['postfix/domains'])->toBe("northname.example ok\n")
        ->and($files['postfix/aliases'])->toBe(implode("\n", [
            'abuse@northname.example shop@shop.invalid',
            'anna@northname.example o1@forward.invalid, o2@forward.invalid',
            'apua@northname.example shop@shop.invalid',
            'bounces@northname.example shop@shop.invalid',
            'hostmaster@northname.example shop@shop.invalid',
            'noreply@northname.example shop@shop.invalid',
            'postmaster@northname.example shop@shop.invalid',
            'security@northname.example shop@shop.invalid',
            // Mail to support stays with the app, whatever the list says.
            'support@northname.example shop@shop.invalid',
            '',
        ]))
        ->and($files['mail/ways.map'])->toBe("o1\tanna@northname.example\tanna@example.org\town\tsend\no2\tanna@northname.example\tanna@example.net\town\tsend\n")
        ->and($files['postfix/access'])->toBe("forwarded@northname.example 550 5.1.1 Answers go to the address of whoever wrote the message, not here\n")
        ->and(json_decode($files['mail/settings.json'], true))->toMatchArray([
            'relay' => ['host' => 'smtp.example.net', 'port' => 587, 'encryption' => 'tls', 'username' => 'shop', 'password' => 'geheim/+=x'],
            'any_sender' => false,
            'sender' => 'forwarded@northname.example',
            'bounces' => 'bounces@northname.example',
            'host' => 'mx1.northname.example',
            'limits' => ['domain' => 200, 'total' => 2000],
        ]);

    // A mail server of its own for forwarded mail.
    mailSettings('forwarding', ['relay_host' => 'Out.example.net', 'relay_port' => 465, 'relay_encryption' => 'ssl', 'relay_username' => 'forward', 'relay_password' => 'other', 'any_sender' => true]);
    expect(json_decode(mailBundle()['mail/settings.json'], true))->toMatchArray(['relay' => ['host' => 'out.example.net', 'port' => 465, 'encryption' => 'ssl', 'username' => 'forward', 'password' => 'other'], 'any_sender' => true])
        ->and(mailBundle()['postfix/transport'])->toBe("* smtp:[smtp.example.net]:587\n");
});

it('names the lists the spam filter must not ask, and always those nobody in business may', function () {
    expect(mailBundle()['rspamd/lists-off.map'])->toContain("zen.spamhaus.org\n", "multi.uribl.com\n", "email.rspamd.com\n")
        ->not->toContain('surbl.org')
        ->not->toContain('ebl.msbl.org');

    mailSettings('forwarding', ['spam_lists' => 'spamhaus']);
    expect(mailBundle()['rspamd/lists-off.map'])->toContain("multi.surbl.org\n", "ebl.msbl.org\n", "email.rspamd.com\n")->not->toContain('spamhaus');
});

it('gives an older agent no files it doesn’t know, so that the box can be updated after the app', function () {
    forwardedRoute();
    expect(array_filter(array_keys(mailBundle('1.2')), fn (string $name): bool => preg_match('#^(nginx/|postfix/(domains|aliases|transport|relay_password)$)#', $name) !== 1))->toBe([])
        // It has nothing to forward with, so it takes nothing in either.
        ->and(mailBundle('1.2')['postfix/domains'])->toBe('')
        ->and(array_keys(mailBundle()))->toContain('postfix/access', 'mail/ways.map', 'mail/settings.json', 'rspamd/lists-off.map')
        // The password of the outgoing server is for the user that sends, and nobody else.
        ->and(substr(sprintf('%o', fileperms($this->box->folder.'/live/mail/settings.json')), -3))->toBe('640');
});

it('sends a message on in the shop’s name, with the answers going to whoever wrote it', function () {
    $route = forwardedRoute();
    $this->box->forwarder($this->relay)->forward('paivi@example.net', "r{$route->id}+tarjous", 'info+tarjous@oma-nimi.com', mailStream([
        'Return-Path' => '<paivi@example.net>',
        'DKIM-Signature' => "v=1; a=rsa-sha256; d=example.net;\n\tb=abc",
        'ARC-Seal' => 'i=1; a=rsa-sha256',
        'X-SES-CONFIGURATION-SET' => 'somebody-else',
        'To' => '"Info, myynti" <info@oma-nimi.com>, "Rikki" <not an address>',
        'Cc' => 'ben@example.org, broken',
        'References' => '<eka@example.net>',
        'Subject' => "=?utf-8?q?K=C3=A4ytt=C3=A4j=C3=A4n?=\n tarjous",
    ], "Hei,\n.piste alussa\n".str_repeat('x', 1500)."\nloppu"));

    $sent = $this->relay->sent[0];
    $id = $this->relay->field('Message-ID');

    expect($this->relay->sent)->toHaveCount(1)
        ->and($sent['from'])->toBe("bounces+{$route->token}@northname.example")
        ->and($sent['to'])->toBe('anna@example.org')
        ->and(decodedHeader($this->relay->field('From')))->toBe('Päivi "P" Virtanen via Northname <forwarded@northname.example>')
        ->and(decodedHeader($this->relay->field('Reply-To')))->toBe('Päivi "P" Virtanen <paivi@example.net>')
        ->and($this->relay->field('To'))->toBe('"Info, myynti" <info@oma-nimi.com>')
        ->and($this->relay->field('Cc'))->toBe('ben@example.org')
        ->and(decodedHeader($this->relay->field('Subject')))->toBe('Käyttäjän tarjous')
        // Another message, in the same conversation.
        ->and($id)->toMatch('/^<[0-9a-f]{32}@northname\.example>$/')
        ->and($this->relay->field('X-Original-Message-ID'))->toBe('<alku@example.net>')
        ->and($this->relay->field('References'))->toBe('<eka@example.net> <alku@example.net>')
        ->and(decodedHeader($this->relay->field('X-Original-From')))->toContain('<paivi@example.net>')
        ->and($this->relay->field('X-Original-Authentication-Results'))->toContain('dmarc=pass')
        ->and($this->relay->field('X-Loop'))->toBe('info@oma-nimi.com')
        // What is true only for the way here, or an order to our mail provider, stays behind.
        ->and($sent['header'])->not->toMatch('/^(DKIM-Signature|ARC-|X-SES-|Return-Path|Authentication-Results|X-Spam)/mi')
        ->and($sent['header'])->toMatch('/^[\x20-\x7E\r\n\t]+$/D')
        ->and($sent['header'])->not->toMatch('/(?<!\r)\n/')
        ->and($sent['body'])->toStartWith("Hei,\r\n.piste alussa\r\n")->toEndWith("\r\nloppu\r\n")
        // No line is longer than mail may have.
        ->and(max(array_map(strlen(...), explode("\r\n", $sent['body']))))->toBeLessThanOrEqual(998)
        ->and(str_replace("\r\n", '', $sent['body']))->toContain(str_repeat('x', 1500));

    // The app hears of it with the next call, once; and the customer's log says from which domain, never who.
    $this->box->agent()->sync();
    $this->box->agent()->sync();
    $event = MailForwardEvent::query()->sole();

    expect($event)->verdict->toBe(MailVerdict::Forwarded)->recipient->toBe('info@oma-nimi.com')->sender_domain->toBe('example.net')
        ->and($event->destination?->address)->toBe('anna@example.org')
        ->and($this->box->file('mail/events'))->toBe('')
        ->and((string) json_encode($event->getAttributes()))->not->toContain('paivi');
});

it('writes a name so that nobody passes for somebody else, whatever the sender calls themselves', function (string $from, ?string $name, ?string $answers) {
    $route = forwardedRoute();
    $this->box->forwarder($this->relay)->forward('env@example.net', "r{$route->id}", 'info@oma-nimi.com', mailStream(['From' => $from]));

    expect(decodedHeader($this->relay->field('From')))->toBe($name)
        ->and($this->relay->field('Reply-To') === null ? null : decodedHeader($this->relay->field('Reply-To')))->toBe($answers);
})->with([
    'an address alone' => ['paivi@example.net', '"paivi at example.net via Northname" <forwarded@northname.example>', 'paivi@example.net'],
    'an address for a name' => ['"ceo@bank.example" <paivi@example.net>', '"ceo at bank.example via Northname" <forwarded@northname.example>', '"ceo@bank.example" <paivi@example.net>'],
    'a comment for a name' => ['paivi@example.net (Päivi)', 'Päivi via Northname <forwarded@northname.example>', 'Päivi <paivi@example.net>'],
    'quotes and a comma' => ['"Virtanen, \"P\"" <paivi@example.net>', '"Virtanen, \"P\" via Northname" <forwarded@northname.example>', '"Virtanen, \"P\"" <paivi@example.net>'],
    'the old Western alphabet' => ["P\xE4ivi <paivi@example.net>", 'Päivi via Northname <forwarded@northname.example>', 'Päivi <paivi@example.net>'],
    'more than one writer' => ['Anna <anna@example.net>, Ben <ben@example.net>', '"Anna via Northname" <forwarded@northname.example>', '"Anna" <anna@example.net>'],
    'nobody at all' => ['undisclosed', '"env at example.net via Northname" <forwarded@northname.example>', 'env@example.net'],
]);

it('keeps where answers were meant to go, and every field once', function () {
    $route = forwardedRoute();
    $message = mailStream(['Reply-To' => 'Myynti <myynti@example.net>, tuki@example.net', 'subject' => 'Toinen otsikko', 'X-Spam-Status' => 'Yes, score=7.31']);
    $this->box->forwarder($this->relay)->forward('', "r{$route->id}", 'info@oma-nimi.com', $message);

    expect($this->relay->field('Reply-To'))->toBe('"Myynti" <myynti@example.net>, tuki@example.net')
        ->and($this->relay->field('Subject'))->toBe('Tarjous')
        // It looks like spam, though not clearly: whoever gets it can sort by this.
        ->and($this->relay->field('X-Spam-Flag'))->toBe('YES');

    $this->box->agent()->sync();
    expect(MailForwardEvent::query()->sole())->verdict->toBe(MailVerdict::Marked)->detail->toBe('Spam score 7.31');
});

it('leaves a message as it is for a mail server that takes any sender, and passes its bounce back', function () {
    mailSettings('forwarding', ['any_sender' => true]);
    $route = forwardedRoute();
    $this->box->forwarder($this->relay)->forward('Paivi+uutiset@example.net', "r{$route->id}", 'info@oma-nimi.com', mailStream(['DKIM-Signature' => 'v=1; d=example.net; b=abc']));
    $from = $this->relay->sent[0]['from'];

    // Nothing its signature covers has changed, and the envelope's sender is ours.
    expect($this->relay->field('From'))->toBe('Päivi "P" Virtanen <paivi@example.net>')
        ->and($this->relay->field('DKIM-Signature'))->toBe('v=1; d=example.net; b=abc')
        ->and($this->relay->field('Message-ID'))->toBe('<alku@example.net>')
        ->and($from)->toMatch("/^bounces\\+r{$route->id}\\.[0-9a-f]{8}\\.[0-9a-z]{1,2}\\.Paivi\\+uutiset=example\\.net@northname\\.example$/D");

    $report = [
        'From' => 'MAILER-DAEMON@mail.example.org', 'Subject' => 'Undelivered', 'Message-ID' => '<dsn@mail.example.org>',
        'Content-Type' => "multipart/report; report-type=delivery-status;\n\tboundary=\"rajat\"",
    ];
    $said = "--rajat\nContent-Type: text/plain\n\nSorry.\n--rajat\nContent-Type: message/delivery-status\n\nReporting-MTA: dns; mail.example.org\n\nFinal-Recipient: rfc822; anna@example.org\nAction: failed\nStatus: 5.1.1\nDiagnostic-Code: smtp; 550 5.1.1 user unknown\n\n--rajat--\n";
    // Some servers write addresses in small letters on the way back.
    $this->box->shopMail($this->relay)->take('', strtolower($from), mailStream($report, $said));

    expect($this->relay->sent)->toHaveCount(2)
        ->and($this->relay->sent[1])->toMatchArray(['from' => '', 'to' => 'paivi+uutiset@example.net'])
        ->and($this->relay->sent[1]['body'])->toContain('550 5.1.1 user unknown')
        ->and(MailDestination::query()->sole())->pause_reason->toBe(MailPauseReason::Bounces)->pause_detail->toBe('550 5.1.1 user unknown');

    // One we didn't sign, or signed long ago, is passed to nobody: we would send mail to whomever a stranger likes.
    $this->box->shopMail($this->relay)->take('', str_replace('Paivi+uutiset', 'uhri', $from), mailStream([...$report, 'Message-ID' => '<dsn2@mail.example.org>'], $said));
    $this->box->clock += 15 * 86400;
    $this->travel(15)->days();
    $this->box->shopMail($this->relay)->take('', $from, mailStream([...$report, 'Message-ID' => '<dsn3@mail.example.org>'], $said));
    expect($this->relay->sent)->toHaveCount(2);
});

it('keeps bounces coming back here when the sender’s address is too long to carry, or there is none', function () {
    mailSettings('forwarding', ['any_sender' => true]);
    $route = forwardedRoute();
    $forwarder = $this->box->forwarder($this->relay);
    $forwarder->forward(str_repeat('a', 60).'@example.net', "r{$route->id}", 'info@oma-nimi.com', mailStream());
    $forwarder->forward('', "r{$route->id}", 'info@oma-nimi.com', mailStream(['Message-ID' => '<toinen@example.net>']));

    expect(array_column($this->relay->sent, 'from'))->toBe(["bounces+{$route->token}@northname.example", '']);
});

it('stops a message that comes round again, and one this installation may not send', function () {
    $route = forwardedRoute('*');
    $forwarder = $this->box->forwarder($this->relay);
    // The name that was written to matters where one address takes them all.
    $forwarder->forward('paivi@example.net', "r{$route->id}", 'Myynti@oma-nimi.com', mailStream(['X-Loop' => 'info@oma-nimi.com']));
    $forwarder->forward('paivi@example.net', "r{$route->id}", 'info@oma-nimi.com', mailStream(['X-Loop' => 'info@oma-nimi.com']));
    expect($this->relay->sent)->toHaveCount(1)
        ->and($this->relay->field('X-Loop'))->toBe('info@oma-nimi.com | myynti@oma-nimi.com');

    // Staging writes only where it may (Settings → Email → Deliver only to), or to itself.
    mailSettings('email', ['deliver_only_to' => 'ben@example.org']);
    $this->box->agent()->sync();
    expect(mailBundle()['mail/ways.map'])->toEndWith("\thold\n");
    $forwarder->forward('paivi@example.net', "r{$route->id}", 'info@oma-nimi.com', mailStream());
    expect($this->relay->sent)->toHaveCount(1);

    // And a way the customer took off while the message was on it leads nowhere.
    $forwarder->forward('paivi@example.net', 'r999999', 'info@oma-nimi.com', mailStream());
    $this->box->agent()->sync();
    expect(ForwardLog::counts($route->alias->domain))->toEqual(['forwarded' => 1, 'loop' => 1, 'held' => 1]);
});

it('writes down a refusal for good, and comes back with the message for anything else', function () {
    $route = forwardedRoute();
    $forward = fn () => $this->box->forwarder($this->relay)->forward('paivi@example.net', "r{$route->id}", 'info@oma-nimi.com', mailStream());

    $this->relay->refuses = new NotNow('The outgoing mail server went silent.');
    expect($forward)->toThrow(NotNow::class);
    $this->relay->refuses = new Refused('552 Message is too big');
    $forward();
    $this->box->agent()->sync();
    expect(MailForwardEvent::query()->sole())->verdict->toBe(MailVerdict::Failed)->detail->toBe('552 Message is too big');

    // Nor is anything lost while there is no outgoing mail server, or no configuration yet.
    mailSettings('email', ['mailer' => 'log']);
    $this->box->agent()->sync();
    expect($forward)->toThrow(NotNow::class, 'no outgoing mail server yet');
    File::deleteDirectory($this->box->folder.'/versions');
    expect($forward)->toThrow(NotNow::class, 'no configuration for mail yet');
});

it('closes the door of a domain that has had its share of the day, and of all once the day’s total is used up', function () {
    mailSettings('forwarding', ['messages_per_domain' => 2, 'messages_total' => 3]);
    $route = forwardedRoute();
    [$other, , $elsewhere] = northnameDnsDomain($this->registry, 'toinen.com');
    $second = forwardedAddress($elsewhere, $other)->routes()->firstOrFail();
    $this->box->agent()->sync();
    $forward = fn (MailRoute $way, string $to) => $this->box->forwarder($this->relay)->forward('paivi@example.net', "r{$way->id}", $to, mailStream());

    $forward($route, 'info@oma-nimi.com');
    $forward($route, 'info@oma-nimi.com');
    // It came in before the door closed: it waits with us.
    expect(fn () => $forward($route, 'info@oma-nimi.com'))->toThrow(NotNow::class, 'oma-nimi.com has had its messages for today');
    $reloads = $this->box->ran('postfix reload');
    $this->box->agent()->sync();
    expect($this->box->file('limits/over'))->toBe("oma-nimi.com 450 4.7.1 This domain has had its share of mail for today, try again later\n")
        ->and($this->box->ran('postfix reload'))->toBe($reloads + 1);
    $this->box->agent()->sync();
    expect($this->box->ran('postfix reload'))->toBe($reloads + 1);

    // The third of all: everybody but the shop itself.
    $forward($second, 'info@toinen.com');
    $this->box->agent()->sync();
    expect($this->box->file('limits/over'))->toContain('toinen.com 450')->not->toContain('northname.example')
        ->and($this->box->agent()->status())->toContain('3 messages today');

    // Another day, in UTC.
    $this->box->clock += 86400;
    $this->travel(1)->days();
    $this->box->agent()->sync();
    expect($this->box->file('limits/over'))->toBe('')
        ->and(File::directories($this->box->folder.'/mail/counts'))->toBe([]);
    $forward($route, 'info@oma-nimi.com');
    expect($this->relay->sent)->toHaveCount(4);
});

it('tells the app of what the spam filter refused, from its log, and of everything until the app has heard it', function () {
    $route = forwardedRoute();
    $line = fn (int $at, string $said): string => ($this->box->clock - $at).'.123456 mx1 rspamd[812]: <a1b2c3>; task; rspamd_task_write_log: '.$said;
    $this->box->journal = implode("\n", [
        $line(20, 'nn-mail action=[reject] score=17.35/10.00 from=<win@Spam.example> rcpts=<Info+x@oma-nimi.com,info@oma-nimi.com> qid=<>'),
        $line(10, 'nn-mail action=[no action] score=0.10/10.00 from=<paivi@example.net> rcpts=<info@oma-nimi.com> qid=<4XyZ>'),
        'whatever else it writes',
        '-- cursor: s=abc;i=1f',
        '',
    ]);

    // The app is away: the box keeps what it has to tell.
    $this->box->tamper = 'nonsense';
    expect(fn () => $this->box->agent()->sync())->toThrow(RuntimeException::class);
    $this->box->tamper = null;
    $this->box->journal = "-- cursor: s=abc;i=1f\n";
    $this->box->agent()->sync();
    $this->box->agent()->sync();

    expect($this->box->ran('journalctl --unit=rspamd --output=short-unix --no-pager --show-cursor --after-cursor=s=abc;i=1f'))->toBeGreaterThan(0)
        ->and(MailForwardEvent::query()->pluck('recipient')->all())->toEqualCanonicalizing(['info+x@oma-nimi.com', 'info@oma-nimi.com'])
        ->and(MailForwardEvent::query()->where('recipient', 'info@oma-nimi.com')->sole())->verdict->toBe(MailVerdict::Refused)->detail->toBe('Spam score 17.35')->sender_domain->toBe('spam.example')
        ->and(MailForwardEvent::query()->whereNotNull('mail_destination_id')->exists())->toBeFalse()
        ->and($route->alias->getAttribute('paused_at'))->toBeNull();
});

it('believes a sender’s address only when it is proven', function (string $results, bool $authentic, string $from = 'paivi@example.net') {
    $message = Message::read(mailStream(['Authentication-Results' => $results, 'From' => $from]));

    expect(Verdict::of($message, 'mx1.northname.example')->authentic)->toBe($authentic);
})->with([
    'DMARC passes' => ['mx1.northname.example; spf=softfail smtp.mailfrom=x@lists.example; dmarc=pass (policy=none) header.from=example.net', true],
    'DMARC fails, whatever else passes' => ['mx1.northname.example; dkim=pass header.d=example.net; dmarc=fail reason="No valid DKIM" header.from=example.net (policy=none)', false],
    'signed by the domain, without DMARC' => ['mx1.northname.example; dkim=pass header.d=example.net header.s=s1; dmarc=none', true],
    'signed by a part of the domain' => ['mx1.northname.example; dkim=pass header.d=mail.example.net header.s=s1; dmarc=none', true],
    'signed by somebody else' => ['mx1.northname.example; dkim=pass header.d=spam.example header.s=s1; spf=pass smtp.mailfrom=x@spam.example; dmarc=none', false],
    'a name that only ends alike' => ['mx1.northname.example; dkim=pass header.d=ample.net; dmarc=none', false],
    'sent from the domain’s own server' => ['mx1.northname.example; dkim=none; spf=pass (mx1.northname.example: domain of paivi@example.net designates 192.0.2.9 as permitted sender) smtp.mailfrom=paivi@example.net; dmarc=none', true],
    'the word of another server' => ['mail.spam.example; dmarc=pass header.from=example.net', false],
    'a server that only begins like ours' => ['mx1.northname.example.spam.example; dmarc=pass header.from=example.net', false],
    'no word at all' => ['', false],
    'no sender' => ['mx1.northname.example; dkim=pass header.d=example.net; dmarc=none', false, 'nobody'],
]);

it('hands mail to the shop to the app, without the attachments', function () {
    $this->box->agent()->sync();
    $this->box->shopMail($this->relay)->take('paivi@example.net', 'support@northname.example', mailStream(
        ['To' => 'support@northname.example', 'Subject' => 'Kysymys', 'Content-Type' => 'multipart/mixed; boundary=raja'],
        "--raja\nContent-Type: text/plain; charset=utf-8\n\nMiten siirrän verkkotunnuksen?\n--raja\nContent-Type: image/png\nContent-Disposition: attachment; filename=\"kuva.png\"\nContent-Transfer-Encoding: base64\n\n".chunk_split(base64_encode(str_repeat('kuva', 5000)), 76, "\n")."--raja--\n",
    ));
    $ticket = SupportTicket::query()->sole();

    expect($ticket)->email->toBe('paivi@example.net')->subject->toBe('Kysymys')
        ->and($ticket->messages()->sole()->body)->toContain('Miten siirrän verkkotunnuksen?')
        ->and($ticket->messages()->sole()->attachments_dropped)->toBe(1);
});

it('drops only what the app can’t use, and comes back while the app is away', function () {
    $this->box->agent()->sync();
    // The app says that nobody can read this: coming back would change nothing.
    $this->box->shopMail($this->relay)->take('', 'support@northname.example', fopen('php://temp', 'r'));

    $take = fn () => $this->box->shopMail($this->relay)->take('paivi@example.net', 'support@northname.example', mailStream());
    withServiceBox(false);
    expect($take)->toThrow(RuntimeException::class, 'HTTP 409');
    withServiceBox();
    $this->box->tamper = 'nonsense';
    expect($take)->toThrow(RuntimeException::class, 'signature');

    // It had the message already, though its answer got lost: once is enough.
    $this->box->tamper = null;
    $take();
    expect(SupportTicket::query()->count())->toBe(1);
});

/**
 * Runs mail.php as Postfix does, against a mail server of its own, and returns its exit code, what it said and what the
 * server heard.
 *
 * @param  list<string>  $answers  What the server says instead of yes (tests/Support/mail-server.php)
 * @return array{code: ?int, said: string, heard: string, events: list<array<string, mixed>>}
 */
function sendThroughServer(string $folder, string $security, array $answers = [], bool $trusted = true): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 2), $certificate);
    openssl_pkey_export($key, $private);
    File::put("{$folder}/server.pem", $private.$certificate);

    $server = new Process([PHP_BINARY, base_path('tests/Support/mail-server.php'), "{$folder}/server.pem", "{$folder}/heard", $security, ...$answers]);
    $server->start();
    $server->waitUntil(fn (string $type, string $said): bool => str_contains($said, "\n"));

    File::ensureDirectoryExists("{$folder}/live/mail");
    File::put("{$folder}/live/mail/ways.map", "r1\tinfo@oma-nimi.com\tanna@example.org\ttok3n\tsend\n");
    File::put("{$folder}/live/mail/settings.json", json_encode([
        'relay' => ['host' => 'localhost', 'port' => (int) $server->getOutput(), 'encryption' => $security === 'ssl' ? 'ssl' : 'tls', 'username' => 'shop', 'password' => 'geheim/+=x'],
        'any_sender' => false, 'sender' => 'forwarded@northname.example', 'bounces' => 'bounces@northname.example', 'shop' => 'Northname', 'host' => 'mx1.northname.example',
        'limits' => ['domain' => 9, 'total' => 9], 'secret' => 'x',
    ]));

    $mail = new Process(
        [PHP_BINARY, base_path('service-box/mail.php'), 'forward', '<paivi@example.net>', 'r1', 'info@oma-nimi.com'],
        env: ['NORTHNAME_BOX_FOLDER' => $folder, 'NORTHNAME_BOX_CA' => $trusted ? "{$folder}/server.pem" : ''],
        input: mailStream([], "Hei,\n.piste\n"),
    );
    $mail->run();

    // It ends by itself after a conversation. One that nobody spoke to is stopped after a moment.
    for ($looks = 0; $server->isRunning() && $looks < 40; $looks++) {
        usleep(50000);
    }

    $server->stop(0);
    $events = array_map(fn (string $line): array => (array) json_decode($line, true), @file("{$folder}/mail/events", FILE_IGNORE_NEW_LINES) ?: []);

    return ['code' => $mail->getExitCode(), 'said' => $mail->getErrorOutput().$mail->getOutput(), 'heard' => (string) @file_get_contents("{$folder}/heard"), 'events' => $events];
}

it('speaks to a mail server over TLS, and only then signs in', function (string $security) {
    $result = sendThroughServer($this->box->folder, $security);

    expect($result['said'])->toBe('')
        ->and($result['code'])->toBe(0)
        ->and($result['heard'])->toContain(
            'tls AUTH PLAIN '.base64_encode("\0shop\0geheim/+=x")."\r\n",
            "tls MAIL FROM:<bounces+tok3n@northname.example> BODY=8BITMIME\r\n",
            "tls RCPT TO:<anna@example.org>\r\n",
            '> Reply-To: ',
            "> \r\n> Hei,\r\n> ..piste\r\n",
            "tls QUIT\r\n",
        )
        ->and(preg_match_all('/^plain (.*)\r$/m', $result['heard'], $plain))->toBe($security === 'ssl' ? 0 : 2)
        ->and($plain[1])->toBe($security === 'ssl' ? [] : ['EHLO mx1.northname.example', 'STARTTLS'])
        ->and(array_column($result['events'], 'verdict'))->toBe(['forwarded']);
})->with(['starttls', 'ssl']);

it('knows a no about the message from one about the shop’s own account', function (array $answers, int $code, string $said, array $verdicts) {
    $result = sendThroughServer($this->box->folder, 'starttls', $answers);

    expect($result['code'])->toBe($code)
        ->and($result['said'].implode(' ', array_map(fn (array $event): string => (string) $event['detail'], $result['events'])))->toContain($said)
        ->and($result['said'])->not->toContain('geheim')->not->toContain(base64_encode("\0shop\0geheim/+=x"))
        ->and(array_column($result['events'], 'verdict'))->toBe($verdicts);
})->with([
    'the mailbox doesn’t exist' => [['RCPT=550 5.1.1 No such user'], 0, '550 5.1.1 No such user', ['failed']],
    'the message is refused' => [['.=554 5.7.1 Message rejected'], 0, '554 5.7.1 Message rejected', ['failed']],
    'the shop’s domain isn’t verified yet' => [['.=554 Message rejected: Email address is not verified.'], 75, 'not verified', []],
    'the password is wrong' => [['AUTH=535 Authentication Credentials Invalid'], 75, 'answered AUTH PLAIN with: 535', []],
    'the server is busy' => [['.=451 4.3.0 Try later'], 75, '451 4.3.0 Try later', []],
    'more than the account may send' => [['MAIL=454 Throttling failure: Daily message quota exceeded.'], 75, 'Daily message quota', []],
]);

it('has the mail user change its own notes, and root nothing in its folder', function () {
    $route = forwardedRoute();
    $this->box->forwarder($this->relay)->forward('paivi@example.net', "r{$route->id}", 'info@oma-nimi.com', mailStream());
    $this->box->agent()->sync();
    expect($this->box->ran('runuser -u nn-mail -- php'))->toBe(1)
        ->and($this->box->ran('/mail.php told 1'))->toBe(1);

    // Where there is nothing to tell, nothing is started: the agent comes round twice a minute.
    $this->box->agent()->sync();
    expect($this->box->ran('runuser -u nn-mail'))->toBe(1);

    // Yesterday's counts go, once.
    $this->box->clock += 86400;
    $this->travel(1)->days();
    $this->box->agent()->sync();
    $this->box->agent()->sync();
    expect($this->box->ran('/mail.php tidy'))->toBe(1)
        ->and(glob($this->box->folder.'/mail/counts/*'))->toBe([]);
});

it('does both when it is started for them', function () {
    $folder = $this->box->folder;
    File::put("{$folder}/mail/events", "{\"id\":\"a\"}\n{\"id\":\"b\"}\n{\"id\":\"c\"}\n");
    File::makeDirectory("{$folder}/mail/counts/2026-01-01", recursive: true);
    File::put("{$folder}/mail/counts/2026-01-01/_all", '...');

    foreach ([['told', '2'], ['tidy']] as $task) {
        $process = new Process([PHP_BINARY, base_path('service-box/mail.php'), ...$task], env: ['NORTHNAME_BOX_FOLDER' => $folder]);
        expect($process->run())->toBe(0)
            ->and($process->getOutput().$process->getErrorOutput())->toBe('');
    }

    expect($this->box->file('mail/events'))->toBe("{\"id\":\"c\"}\n")
        ->and(glob("{$folder}/mail/counts/*"))->toBe([]);
});

it('writes nothing but names into Postfix’s list of who has had their share', function () {
    mailSettings('forwarding', ['messages_per_domain' => 2]);
    forwardedRoute();
    $this->box->agent()->sync();
    $today = $this->box->folder.'/mail/counts/'.gmdate('Y-m-d', $this->box->clock);
    File::makeDirectory($today, recursive: true);

    // A name of a file is whatever the mail user calls it.
    foreach (['oma-nimi.com', "toinen.fi OK\nkolmas.fi", 'kaikki FILTER smtp:[203.0.113.9]', '_all'] as $name) {
        File::put("{$today}/{$name}", '...');
    }

    $this->box->agent()->sync();
    expect($this->box->file('limits/over'))->toBe("oma-nimi.com 450 4.7.1 This domain has had its share of mail for today, try again later\n");
});

it('hands nothing to a server that says more than it should before the encryption', function () {
    // Whoever sits in between could have put an answer there, for us to take for one that came under the encryption.
    $result = sendThroughServer($this->box->folder, 'starttls', ["STARTTLS=220 Go ahead\r\n250 AUTH PLAIN"]);

    expect($result['code'])->toBe(75)
        ->and($result['said'])->toContain('more than it should')
        ->and($result['heard'])->not->toContain('AUTH')->not->toContain('MAIL FROM');
});

it('hands nothing to a server it can’t trust', function () {
    $result = sendThroughServer($this->box->folder, 'starttls', trusted: false);

    expect($result['code'])->toBe(75)
        ->and($result['said'])->toContain('no certificate we trust')
        ->and($result['heard'])->not->toContain('AUTH')->not->toContain('MAIL FROM')
        ->and($result['events'])->toBe([]);
});

it('comes back with a message when it is started in a way it doesn’t know', function () {
    $process = new Process([PHP_BINARY, base_path('service-box/mail.php'), 'deliver']);
    expect($process->run())->toBe(75)
        ->and($process->getErrorOutput())->toContain('Usage: mail.php forward');
});

it('uses only what the box has: PHP without the multibyte extension', function (string $file) {
    $names = array_map(
        fn (PhpToken $token): string => strtolower(ltrim($token->text, '\\')),
        array_filter(PhpToken::tokenize((string) file_get_contents(base_path("service-box/{$file}"))), fn (PhpToken $token): bool => $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])),
    );

    expect(array_values(array_filter($names, fn (string $name): bool => str_starts_with($name, 'mb_') || str_starts_with($name, 'curl_'))))->toBe([]);
})->with(['agent.php', 'mail.php']);
