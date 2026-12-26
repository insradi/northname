<?php

namespace App\Api\Webhooks;

/**
 * Sends a webhook over HTTPS (P74). The connection goes to the addresses that were checked, whatever the name says by then; the
 * certificate must be valid for the name; no redirect is followed; and the answer's body is thrown away unread.
 */
class CurlTransport implements WebhookTransport
{
    /** Bytes of an answer that are let in before the line is cut: nobody looks at them. */
    private const ANSWER_BYTES = 65536;

    public function __construct(private readonly ?string $authorities = null) {}

    public function post(string $url, array $addresses, array $headers, string $body): int
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?: 443;
        $seconds = config()->integer('northname.webhooks.timeout_seconds');
        $received = 0;
        $handle = curl_init($url);

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [...array_map(fn (string $name, string $value): string => "{$name}: {$value}", array_keys($headers), array_values($headers)), 'Expect:'],
            CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', array_map(fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address, $addresses))],
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(5, $seconds),
            CURLOPT_TIMEOUT => $seconds,
            CURLOPT_WRITEFUNCTION => function ($handle, string $part) use (&$received): int {
                $received += strlen($part);

                return $received > self::ANSWER_BYTES ? -1 : strlen($part);
            },
        ]);

        if ($this->authorities !== null) {
            curl_setopt($handle, CURLOPT_CAINFO, $this->authorities);
        }

        curl_exec($handle);
        $error = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        // Cut off because it said too much, or slow to finish: it has answered all the same.
        if ($status !== 0 && ($error === 0 || $error === CURLE_WRITE_ERROR || $error === CURLE_OPERATION_TIMEDOUT)) {
            return $status;
        }

        throw new WebhookProblem(match ($error) {
            CURLE_OPERATION_TIMEDOUT => WebhookProblem::TIMEOUT,
            CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CACERT_BADFILE => WebhookProblem::TLS,
            default => WebhookProblem::NO_CONNECTION,
        });
    }
}
