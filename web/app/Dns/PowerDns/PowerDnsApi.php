<?php

namespace App\Dns\PowerDns;

use App\Dns\DnsError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * PowerDNS's HTTP API on server (127.0.0.1:8081, `northname.dns.powerdns`). The key travels in a header only; every
 * error is a DnsError built here, so neither the key nor a request carrying it can reach a message or a log.
 * PowerDNS's own error text ("Could not find domain …") is safe and is passed on for staff.
 */
class PowerDnsApi
{
    /**
     * @return array<array-key, mixed>|null Null when PowerDNS says there is no such thing (404)
     */
    public function get(string $path): ?array
    {
        $response = $this->send('GET', $path);

        if ($response->status() === 404) {
            return null;
        }

        $this->check($response, $path);

        return $this->json($response);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<array-key, mixed>
     */
    public function post(string $path, array $body): array
    {
        $response = $this->send('POST', $path, $body);
        $this->check($response, $path);

        return $this->json($response);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function patch(string $path, array $body): void
    {
        $this->check($this->send('PATCH', $path, $body), $path);
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    public function put(string $path, ?array $body = null): void
    {
        $this->check($this->send('PUT', $path, $body), $path);
    }

    /**
     * @return bool False when there was nothing to delete (404)
     */
    public function delete(string $path): bool
    {
        $response = $this->send('DELETE', $path);

        if ($response->status() === 404) {
            return false;
        }

        $this->check($response, $path);

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function send(string $method, string $path, ?array $body = null): Response
    {
        try {
            return $this->client()->send($method, ltrim($path, '/'), $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            throw DnsError::retryable(DnsError::UNREACHABLE, "PowerDNS did not answer ({$method} {$this->display($path)}).");
        }
    }

    private function client(): PendingRequest
    {
        $key = config('northname.dns.powerdns.api_key');

        if (! is_string($key) || $key === '') {
            throw DnsError::retryable(DnsError::NOT_CONFIGURED, 'PDNS_API_KEY is not set in this environment (infra/scripts/21-dns-hosting.sh writes it).');
        }

        return Http::baseUrl(rtrim(config()->string('northname.dns.powerdns.url'), '/').'/')
            ->withHeaders(['X-API-Key' => $key])
            ->acceptJson()
            ->timeout(config()->integer('northname.dns.powerdns.timeout_seconds'));
    }

    private function check(Response $response, string $path): void
    {
        if ($response->successful()) {
            return;
        }

        $error = $response->json('error');
        $message = sprintf(
            'PowerDNS answered %d to %s: %s',
            $response->status(),
            $this->display($path),
            is_string($error) && $error !== '' ? Str::limit($error, 180) : 'no reason given',
        );

        throw $response->serverError()
            ? DnsError::retryable(DnsError::REJECTED, $message)
            : DnsError::permanent(DnsError::REJECTED, $message);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(Response $response): array
    {
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    /**
     * The path without the server prefix, for messages.
     */
    private function display(string $path): string
    {
        return rawurldecode((string) preg_replace('#^/?servers/[^/]+/#', '', $path));
    }
}
