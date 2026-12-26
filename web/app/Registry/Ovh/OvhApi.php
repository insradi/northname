<?php

namespace App\Registry\Ovh;

use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use App\Settings\MissingSettingException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * One call to OVH's API (P28).
 *
 * Every request is signed: `X-Ovh-Signature` is `"$1$" . sha1(secret + "+" + consumerKey + "+" + METHOD + "+" +
 * fullUrl + "+" + body + "+" + timestamp)`. The timestamp must be OVH's, not ours, so `/auth/time` is read once and
 * the difference from the local clock is cached; a server whose clock has drifted would otherwise be refused.
 *
 * **Nothing secret ever leaves this class**: the application key, the application secret, the consumer key and the
 * signature are never put into an exception, a log or an error shown to staff. OVH's own `message` and `class` are
 * safe and are passed through.
 */
class OvhApi
{
    private const CLOCK_OFFSET = 'ovh:clock-offset';

    public function __construct(private readonly RegistrySettings $settings) {}

    /**
     * @return array<array-key, mixed>
     */
    public function get(string $path): array
    {
        return $this->send('GET', $path);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<array-key, mixed>
     */
    public function post(string $path, array $body = []): array
    {
        return $this->send('POST', $path, $body);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<array-key, mixed>
     */
    public function put(string $path, array $body = []): array
    {
        return $this->send('PUT', $path, $body);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function delete(string $path): array
    {
        return $this->send('DELETE', $path);
    }

    /**
     * Whether the credentials are complete enough to try a call at all.
     */
    public function isConfigured(): bool
    {
        return $this->settings->ovhConfigured();
    }

    /**
     * OVH's own clock, which every signature is built on.
     */
    public function time(): int
    {
        $offset = Cache::get(self::CLOCK_OFFSET);

        if (! is_int($offset)) {
            $offset = $this->readClockOffset();
            Cache::put(self::CLOCK_OFFSET, $offset, now()->addHour());
        }

        return time() + $offset;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<array-key, mixed>
     */
    private function send(string $method, string $path, array $body = []): array
    {
        try {
            $host = $this->settings->ovhApiHost();
            $applicationKey = $this->settings->ovhApplicationKey();
            $secret = $this->settings->ovhApplicationSecret();
            $consumerKey = $this->settings->ovhConsumerKey();
        } catch (MissingSettingException $exception) {
            throw RegistryError::needsHuman(RegistryError::MISSING_SETTING, $exception->getMessage());
        }

        $url = $host.$path;

        // The signature covers the body exactly as it is sent, so it is encoded once and reused.
        $payload = in_array($method, ['GET', 'DELETE'], true)
            ? ''
            : (string) json_encode($body === [] ? (object) [] : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $timestamp = $this->time();

        $signature = '$1$'.sha1($secret.'+'.$consumerKey.'+'.$method.'+'.$url.'+'.$payload.'+'.$timestamp);

        $request = Http::timeout(config()->integer('northname.ovh.timeout_seconds'))
            ->acceptJson()
            ->withHeaders([
                'X-Ovh-Application' => $applicationKey,
                'X-Ovh-Consumer' => $consumerKey,
                'X-Ovh-Timestamp' => (string) $timestamp,
                'X-Ovh-Signature' => $signature,
                'Content-Type' => 'application/json',
            ]);

        try {
            $response = $payload === ''
                ? $request->send($method, $url)
                : $request->withBody($payload, 'application/json')->send($method, $url);
        } catch (ConnectionException) {
            throw RegistryError::retryable(RegistryError::CONNECTION_FAILED, "OVH did not answer the {$method} {$path} request.");
        }

        return $this->payload($method, $path, $response);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function payload(string $method, string $path, Response $response): array
    {
        if (! $response->successful()) {
            throw $this->error($method, $path, $response);
        }

        $json = $response->json();

        // Some endpoints answer with a bare value (a string, a number, a list); callers get it under `value`.
        return is_array($json) ? $json : ['value' => $json];
    }

    private function error(string $method, string $path, Response $response): RegistryError
    {
        $message = $response->json('message');
        $message = is_string($message) && $message !== '' ? $message : "HTTP {$response->status()}";
        $class = $response->json('class');
        $class = is_string($class) ? $class : '';
        $shown = "OVH refused {$method} {$path}: {$message}";
        $text = mb_strtolower($message.' '.$class);

        return match (true) {
            $response->status() === 404 => RegistryError::permanent(RegistryError::OBJECT_NOT_FOUND, $shown),
            $response->status() === 403 || $response->status() === 401 => RegistryError::needsHuman(
                'ovh_access',
                $shown.' Check the consumer key\'s rights with registry:ovh-check.',
            ),
            $response->status() === 429 => RegistryError::retryable(RegistryError::RATE_LIMITED, $shown, 60),
            $response->status() >= 500 => RegistryError::retryable(RegistryError::CONNECTION_FAILED, $shown),
            $this->mentions($text, ['not available', 'already registered', 'unavailable']) => RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, $shown),
            str_contains($text, 'auth') && str_contains($text, 'code') => RegistryError::permanent(RegistryError::AUTH_CODE_INVALID, $shown),
            $this->mentions($text, ['credit', 'payment', 'fidelity']) => RegistryError::needsHuman('ovh_payment', $shown.' Check the OVH account balance and payment method.'),
            default => RegistryError::permanent('ovh_error', $shown),
        };
    }

    /**
     * @param  list<string>  $needles
     */
    private function mentions(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `/auth/time` needs no signature: it is how a caller learns OVH's clock in the first place.
     */
    private function readClockOffset(): int
    {
        try {
            $response = Http::timeout(config()->integer('northname.ovh.timeout_seconds'))
                ->get($this->settings->ovhApiHost().'/auth/time');
        } catch (ConnectionException) {
            throw RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'OVH did not answer the clock request.');
        }

        $body = trim($response->body());

        if (! $response->successful() || ! is_numeric($body)) {
            throw RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'OVH did not give its server time, so no request can be signed.');
        }

        return (int) $body - time();
    }
}
