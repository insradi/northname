<?php

namespace App\OwnRenewals;

/**
 * Asks a registry's whois server (TCP port 43, plain text) about one name (P55). Null when it can't be reached.
 */
class WhoisQuery
{
    public function query(string $server, string $question, int $timeoutSeconds = 10): ?string
    {
        $socket = @stream_socket_client("tcp://{$server}:43", $code, $message, $timeoutSeconds);

        if ($socket === false) {
            return null;
        }

        stream_set_timeout($socket, $timeoutSeconds);
        fwrite($socket, $question."\r\n");
        $answer = stream_get_contents($socket);
        fclose($socket);

        return $answer === false || $answer === '' ? null : $answer;
    }
}
