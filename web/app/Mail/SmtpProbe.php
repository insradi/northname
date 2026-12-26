<?php

namespace App\Mail;

use App\Support\Brand;
use RuntimeException;

/**
 * "Test connection" for Settings → Email (P44): connects to the SMTP server, starts TLS, signs in and says goodbye,
 * without sending anything. The account name and password go to the server only; errors carry the server's reply,
 * which never repeats them.
 */
class SmtpProbe
{
    /**
     * @return list<string> What worked, step by step
     *
     * @throws RuntimeException With the step that failed and the server's reply
     */
    public function check(string $host, int $port, string $encryption, ?string $username, ?string $password, int $timeout = 15): array
    {
        $steps = [];
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $target = ($encryption === 'ssl' ? 'ssl' : 'tcp')."://{$host}:{$port}";
        $stream = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);

        if ($stream === false) {
            throw new RuntimeException("Could not connect to {$host}:{$port}: ".($errstr !== '' ? $errstr : "error {$errno}").'.');
        }

        try {
            stream_set_timeout($stream, $timeout);
            $this->expect($stream, 220, 'greeting');
            $steps[] = $encryption === 'ssl' ? "Connected to {$host}:{$port} over TLS." : "Connected to {$host}:{$port}.";
            $ehlo = 'EHLO '.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: Brand::domain());
            $this->command($stream, $ehlo, 250, 'EHLO');

            if ($encryption !== 'ssl') {
                $this->command($stream, 'STARTTLS', 220, 'STARTTLS');

                // What came along before the encryption could be from anybody on the way (P51).
                if (stream_get_meta_data($stream)['unread_bytes'] > 0) {
                    throw new RuntimeException('The server said more than it should before the encryption.');
                }

                if (stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                    throw new RuntimeException('The TLS handshake failed (STARTTLS), or the certificate did not verify.');
                }

                $this->command($stream, $ehlo, 250, 'EHLO after STARTTLS');
                $steps[] = 'TLS started, certificate verified.';
            }

            if ($username !== null && $username !== '') {
                $this->command($stream, 'AUTH LOGIN', 334, 'AUTH LOGIN');
                $this->command($stream, base64_encode($username), 334, 'AUTH LOGIN (account name)');
                $this->command($stream, base64_encode((string) $password), 235, 'AUTH LOGIN (password)');
                $steps[] = 'Signed in.';
            }

            @fwrite($stream, "QUIT\r\n");
        } finally {
            fclose($stream);
        }

        return $steps;
    }

    /**
     * @param  resource  $stream
     */
    private function command($stream, string $line, int $code, string $step): void
    {
        if (@fwrite($stream, $line."\r\n") === false) {
            throw new RuntimeException("The connection closed during {$step}.");
        }

        $this->expect($stream, $code, $step);
    }

    /**
     * Reads a (possibly multi-line) reply and checks its code.
     *
     * @param  resource  $stream
     */
    private function expect($stream, int $code, string $step): void
    {
        $reply = '';

        while (($line = fgets($stream, 1024)) !== false) {
            $reply .= $line;

            // "250-..." continues, "250 ..." ends the reply.
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        if ($reply === '') {
            throw new RuntimeException("No answer from the server during {$step} (timed out or closed).");
        }

        if ((int) substr($reply, 0, 3) !== $code) {
            throw new RuntimeException("The server refused {$step}: ".trim(preg_replace('/\s+/', ' ', $reply) ?? $reply));
        }
    }
}
