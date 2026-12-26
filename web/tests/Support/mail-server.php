<?php

/*
 * A mail server that takes one message and writes down everything it hears, for the test of the service box's own SMTP
 * (BoxMailTest). It runs as a process of its own, prints the port it listens on, and ends after one conversation.
 *
 *   mail-server.php <key and certificate> <file for what it hears> <starttls|ssl> [<command>=<answer> …]
 *
 * An answer given for a command replaces its yes: RCPT="550 5.1.1 No such user", or .="554 …" for the whole message.
 */

[, $certificate, $file, $security] = $argv;
$answers = [];

foreach (array_slice($argv, 4) as $answer) {
    [$command, $said] = explode('=', $answer, 2);
    $answers[$command] = $said;
}

$server = stream_socket_server('tcp://127.0.0.1:0', $number, $why, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $certificate]]));
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

$line = stream_socket_accept($server, 20);
stream_set_timeout($line, 20);
$heard = '';
$secure = false;
$encrypt = function () use ($line, &$secure): void {
    $secure = stream_socket_enable_crypto($line, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true;
};
$say = function (string $command, string $yes) use ($line, $answers, $file, &$heard): void {
    // Written down before it is answered: whoever has the answer may look at once.
    file_put_contents($file, $heard);
    fwrite($line, ($answers[$command] ?? $yes)."\r\n");
};

if ($security === 'ssl') {
    $encrypt();
}

$say('CONNECT', '220 mail.test ESMTP');

while (($said = fgets($line)) !== false) {
    $heard .= ($secure ? 'tls ' : 'plain ').$said;
    $command = strtoupper(strtok(rtrim($said), ' '));

    if ($command === 'DATA') {
        $say('DATA', '354 Go on');

        while (($text = fgets($line)) !== false && $text !== ".\r\n") {
            $heard .= '> '.$text;
        }

        $say('.', '250 2.0.0 Taken');
    } elseif ($command === 'STARTTLS') {
        $say('STARTTLS', '220 Ready');
        $encrypt();
    } elseif ($command === 'EHLO') {
        $say('EHLO', "250-mail.test\r\n250-8BITMIME\r\n250 ".($secure ? 'AUTH PLAIN LOGIN' : 'STARTTLS'));
    } elseif ($command === 'AUTH') {
        // Some send the login along, others wait to be asked for it.
        if (substr_count(trim($said), ' ') === 1) {
            fwrite($line, "334 \r\n");
            $heard .= ($secure ? 'tls ' : 'plain ').fgets($line);
        }

        $say('AUTH', '235 2.7.0 Welcome');
    } elseif ($command === 'QUIT') {
        break;
    } else {
        $say($command, '250 2.1.0 OK');
    }

    file_put_contents($file, $heard);
}

file_put_contents($file, $heard);
