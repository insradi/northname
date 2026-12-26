<?php

namespace Northname\EppWorker\Node;

final class CurlTransport implements HttpTransport
{
    public function post(string $url, array $headers, string $body, int $timeoutSeconds): HttpResponse
    {
        $handle = curl_init($url);

        if ($handle === false) {
            throw new NodeApiException('Could not start an HTTP request.');
        }

        $received = [];
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);

        $response = curl_exec($handle);

        if (! is_string($response)) {
            // The curl error names the host and the reason, never the body or the signature.
            throw new NodeApiException('Server did not answer: '.curl_error($handle));
        }

        return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $received, $response);
    }
}
