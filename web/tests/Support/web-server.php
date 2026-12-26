<?php

/*
 * A small HTTPS server for one connection (P74), to try the webhooks' sender on something real:
 *
 *   php web-server.php <certificate with its key> <file for what it heard> <how it answers>
 *
 * It says its port on the first line of its output, writes the request to the file, and answers with the given status; "slow"
 * never answers, "endless" never stops, and "redirect" sends the caller somewhere else.
 */

[, $certificate, $heard, $answer] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => $certificate]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

$client = @stream_socket_accept($server, 10);

if ($client === false || ! @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
    exit(1);
}

stream_set_timeout($client, 5);
$request = '';

while (! str_contains($request, "\r\n\r\n") && ! feof($client)) {
    $request .= (string) fgets($client);
}

$length = preg_match('/^content-length: (\d+)/im', $request, $found) === 1 ? (int) $found[1] : 0;
$request .= $length === 0 ? '' : (string) stream_get_contents($client, $length);
file_put_contents($heard, $request);

if ($answer === 'slow') {
    sleep(5);
    exit(0);
}

if ($answer === 'endless') {
    fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n");

    while (@fwrite($client, str_repeat('x', 65536)) > 0);

    exit(0);
}

$status = $answer === 'redirect' ? "302 Found\r\nLocation: https://127.0.0.1:1/" : "{$answer} Answer";
fwrite($client, "HTTP/1.1 {$status}\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
fclose($client);
