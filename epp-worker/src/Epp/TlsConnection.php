<?php

namespace Northname\EppWorker\Epp;

/**
 * TLS to the EPP server with the client certificate. The server's certificate is always verified (system CAs, or
 * EPP_CA_FILE when Traficom's chain needs pinning): the password goes over this connection.
 */
final class TlsConnection implements Connection
{
    /** @var resource|null */
    private $stream;

    private function __construct(private readonly int $timeoutSeconds, mixed $stream)
    {
        $this->stream = is_resource($stream) ? $stream : null;
    }

    /**
     * @throws ConnectionFailed
     */
    public static function open(TlsOptions $options): self
    {
        foreach ([$options->clientCert, $options->clientKey] as $file) {
            if (! is_readable($file)) {
                throw new ConnectionFailed("The client certificate or key {$file} is not readable by the worker.");
            }
        }

        $ssl = [
            'local_cert' => $options->clientCert,
            'local_pk' => $options->clientKey,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $options->host,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];

        if ($options->caFile !== null) {
            $ssl['cafile'] = $options->caFile;
        }

        $errors = [];
        set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $stream = stream_socket_client(
                "tls://{$options->host}:{$options->port}",
                $number,
                $text,
                $options->timeoutSeconds,
                STREAM_CLIENT_CONNECT,
                stream_context_create(['ssl' => $ssl]),
            );
        } finally {
            restore_error_handler();
        }

        if ($stream === false) {
            $detail = trim($text !== '' ? $text : implode(' ', array_slice($errors, -2)));

            throw new ConnectionFailed("Could not connect to {$options->host}:{$options->port}: ".mb_substr($detail, 0, 200));
        }

        stream_set_timeout($stream, $options->timeoutSeconds);

        return new self($options->timeoutSeconds, $stream);
    }

    public function send(string $xml): void
    {
        $data = Frame::encode($xml);
        $written = 0;

        while ($written < strlen($data)) {
            $chunk = $this->stream === null ? false : @fwrite($this->stream, substr($data, $written));

            if ($chunk === false || $chunk === 0) {
                $this->close();

                throw new ConnectionFailed('The EPP connection closed while sending.');
            }

            $written += $chunk;
        }
    }

    public function receive(): string
    {
        $length = Frame::payloadLength($this->read(4));

        return $length === 0 ? '' : $this->read($length);
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    private function read(int $bytes): string
    {
        $buffer = '';
        $deadline = microtime(true) + $this->timeoutSeconds;

        while (strlen($buffer) < $bytes) {
            $chunk = $this->stream === null ? false : @fread($this->stream, $bytes - strlen($buffer));
            $timedOut = $this->stream !== null && (stream_get_meta_data($this->stream)['timed_out'] || microtime(true) > $deadline);

            if ($chunk === false || ($chunk === '' && ($timedOut || $this->stream === null || feof($this->stream)))) {
                $this->close();

                throw new ConnectionFailed($timedOut ? 'The EPP server did not answer in time.' : 'The EPP server closed the connection.');
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }
}
