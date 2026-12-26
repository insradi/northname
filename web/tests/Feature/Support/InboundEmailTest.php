<?php

use App\Helpdesk\Inbound\InboundEmail;
use App\Helpdesk\Inbound\ReplyText;

/*
 * P58: reading an email that reached the support address (P62 delivers them), and finding what the customer wrote in a
 * reply above the history their mail program quoted.
 */

it('reads the sender, recipients, subject, IDs and text of an email, in UTF-8', function () {
    $email = InboundEmail::parse(implode("\r\n", [
        'From maija@example.org Wed Sep 30 12:00:00 2026',
        'Return-Path: <maija@example.org>',
        'From: =?iso-8859-1?q?Maija_Meik=E4l=E4inen?= <Maija@Example.org>',
        'To: "Northname" <support+abcdefghijklmnopqrstuvwx@northname.example>,',
        ' other@example.org',
        'Cc: colleague@example.org',
        'Subject: =?utf-8?q?K=C3=A4ytt=C3=A4j=C3=A4n_kysymys?=',
        'Message-ID: <abc123@mail.example.org>',
        'In-Reply-To: <first@northname.example>',
        'References: <zero@northname.example> <first@northname.example>',
        'Content-Type: text/plain; charset="iso-8859-1"',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        'Hyv=E4=E4 p=E4iv=E4=E4!',
        'Toinen rivi, joka on pitk=',
        '=E4.',
    ]));

    expect($email->from)->toBe('maija@example.org')
        ->and($email->fromName)->toBe('Maija Meikäläinen')
        ->and($email->recipients)->toBe(['support+abcdefghijklmnopqrstuvwx@northname.example', 'other@example.org', 'colleague@example.org'])
        ->and($email->subject)->toBe('Käyttäjän kysymys')
        ->and($email->messageId)->toBe('abc123@mail.example.org')
        ->and($email->references)->toBe(['first@northname.example', 'zero@northname.example'])
        ->and($email->text)->toBe("Hyvää päivää!\nToinen rivi, joka on pitkä.")
        ->and($email->attachments)->toBe(0)
        ->and($email->automatic)->toBeFalse();
});

it('takes the plain part of an alternative, counts the attachments, and not the pictures inside the HTML', function () {
    $email = InboundEmail::parse(implode("\r\n", [
        'From: maija@example.org',
        'To: support@northname.example',
        'Subject: With attachments',
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="mixed"',
        '',
        'This is a multi-part message in MIME format.',
        '--mixed',
        'Content-Type: multipart/alternative; boundary=alt',
        '',
        '--alt',
        'Content-Type: text/plain; charset=utf-8',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode("Tässä kuvakaappaus.\n"),
        '--alt',
        'Content-Type: multipart/related; boundary=rel',
        '',
        '--rel',
        'Content-Type: text/html; charset=utf-8',
        '',
        '<p>Tässä <b>kuvakaappaus</b>.</p>',
        '--rel',
        'Content-Type: image/png',
        'Content-ID: <logo>',
        'Content-Disposition: inline',
        '',
        'iVBORw0KGgo=',
        '--rel--',
        '--alt--',
        '--mixed',
        'Content-Type: image/png; name="screenshot.png"',
        'Content-Disposition: attachment; filename="screenshot.png"',
        'Content-Transfer-Encoding: base64',
        '',
        'iVBORw0KGgo=',
        '--mixed',
        'Content-Type: application/pdf',
        'Content-Disposition: attachment; filename*=utf-8\'\'lasku%20%C3%A4.pdf',
        '',
        'JVBERi0=',
        '--mixed--',
    ]));

    expect($email->text)->toBe('Tässä kuvakaappaus.')
        ->and($email->attachments)->toBe(2);
});

it('reads an HTML-only email as text, without the history quoted in it', function () {
    $email = InboundEmail::parse(implode("\r\n", [
        'From: maija@example.org',
        'Subject: Re: help',
        'Content-Type: text/html; charset=utf-8',
        '',
        '<html><head><style>p{color:red}</style></head><body><div>Kiitos &amp; hei!<br>Maija</div>',
        '<div class="gmail_quote"><div>ke 30.9.2026 klo 12.00 Northname kirjoitti:</div><blockquote>Hello!</blockquote></div></body></html>',
    ]));

    expect($email->text)->toBe("Kiitos & hei!\nMaija");
});

it('knows mail a machine sent, which nobody answers', function (string $header) {
    $raw = implode("\r\n", ['From: someone@example.org', 'To: support@northname.example', 'Subject: x', $header, '', 'Body']);

    expect(InboundEmail::parse($raw)->automatic)->toBeTrue();
})->with([
    'an automatic reply' => 'Auto-Submitted: auto-replied',
    'an out-of-office reply' => 'X-Autoreply: yes',
    'a mailing list' => 'List-Id: <news.example.org>',
    'bulk mail' => 'Precedence: bulk',
    'a bounce' => 'Return-Path: <>',
    'a delivery report' => 'Content-Type: multipart/report; report-type=delivery-status; boundary=x',
]);

it('takes a person’s mail as a person’s', function () {
    $raw = implode("\r\n", ['From: someone@example.org', 'To: support@northname.example', 'Subject: x', 'Auto-Submitted: no', '', 'Body']);

    expect(InboundEmail::parse($raw)->automatic)->toBeFalse();
});

it('keeps only what the customer wrote above the quoted history', function (string $reply, string $expected) {
    expect(ReplyText::extract($reply))->toBe($expected);
})->with([
    'Gmail, English, the attribution wrapped' => [implode("\n", [
        'Thanks!', '', 'On Wed, 30 Sep 2026 at 12:00, Northname <', 'support+abc@northname.example> wrote:', '',
        '> Hello!', '> ##- Write your reply above this line -##', '> We answered.',
    ]), 'Thanks!'],
    'Gmail, Finnish' => [implode("\n", [
        'Kiitos!', '', 'ke 30.9.2026 klo 12.00 Northname <support+abc@northname.example> kirjoitti:', '',
        '> Hei!', '> ##- Kirjoita vastauksesi tämän rivin yläpuolelle -##',
    ]), 'Kiitos!'],
    'Gmail, Swedish, the attribution wrapped' => [implode("\n", [
        'Tack!', '', 'Den ons 30 sep. 2026 kl 12:00 skrev Northname <', 'support+abc@northname.example>:', '',
        '> Hej!', '> ##- Skriv ditt svar ovanför den här raden -##',
    ]), 'Tack!'],
    'Outlook, nothing quoted' => [implode("\n", [
        'Thank you.', 'Maija', '', '________________________________', 'From: Northname <support+abc@northname.example>',
        'Sent: Wednesday, 30 September 2026 12.00', 'To: Maija <maija@example.org>', 'Subject: Support request SR-000001',
        '', 'Hello!', '', '##- Write your reply above this line -##', '', 'We answered.',
    ]), "Thank you.\nMaija"],
    'no reply line, the history quoted' => [implode("\n", [
        'Yes, please.', '', 'On Wed, 30 Sep 2026, Northname wrote:', '> Shall we?',
    ]), 'Yes, please.'],
    'answering a quoted question' => [implode("\n", [
        '> What is the order number?', '1A2B3C4D', '', '##- Write your reply above this line -##',
    ]), "> What is the order number?\n1A2B3C4D"],
    'written below the history: all of it kept' => [implode("\n", [
        'On Wed, 30 Sep 2026, Northname wrote:', '> Shall we?', '', 'Yes.',
    ]), "On Wed, 30 Sep 2026, Northname wrote:\n> Shall we?\n\nYes."],
]);
