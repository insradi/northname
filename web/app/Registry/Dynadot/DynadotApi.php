<?php

namespace App\Registry\Dynadot;

use App\Node\Sleeper;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * One call to Dynadot's api3.json.
 *
 * - The API key goes in the query string, so the URL is a secret: it never appears in an error, a log or an
 *   exception. Dynadot's own `Error` texts are safe to show staff and are passed through.
 * - Every response is HTTP 200; success is `ResponseCode` 0 in the body.
 * - The regular tier allows one request a second on one thread, so calls are serialised across the whole app
 *   with a cache lock plus the time of the last call.
 */
class DynadotApi
{
    private const LOCK = 'dynadot:api';

    private const LAST_CALL = 'dynadot:last-call-ms';

    public function __construct(
        private readonly RegistrySettings $settings,
        private readonly Sleeper $sleeper,
    ) {}

    /**
     * @param  array<string, string>  $params
     * @return array<string, mixed> The response body without its wrapper key
     */
    public function call(string $command, array $params = []): array
    {
        $url = $this->settings->dynadotSandbox()
            ? config()->string('northname.dynadot.sandbox_url')
            : config()->string('northname.dynadot.url');

        $query = $params + ['key' => $this->settings->dynadotApiKey(), 'command' => $command];

        $response = $this->serialised(function () use ($url, $query, $command): Response {
            try {
                return Http::timeout(config()->integer('northname.dynadot.timeout_seconds'))
                    ->withoutRedirecting()
                    ->get($url, $query);
            } catch (ConnectionException) {
                // The message would contain the URL, and the URL contains the API key.
                throw RegistryError::retryable(RegistryError::CONNECTION_FAILED, "Dynadot did not answer the {$command} request.");
            }
        });

        return $this->payload($command, $response);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $command, Response $response): array
    {
        if ($response->serverError()) {
            throw RegistryError::retryable(RegistryError::CONNECTION_FAILED, "Dynadot answered {$response->status()} to the {$command} request.");
        }

        $body = $response->json();
        $payload = is_array($body) && $body !== [] ? reset($body) : null;

        if (! is_array($payload)) {
            throw RegistryError::retryable('dynadot_bad_response', "Dynadot sent an answer to {$command} that could not be read.");
        }

        if ((string) ($payload['ResponseCode'] ?? '-1') !== '0') {
            throw $this->error($command, $payload);
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function error(string $command, array $payload): RegistryError
    {
        $message = is_string($payload['Error'] ?? null) ? $payload['Error'] : (string) ($payload['Status'] ?? 'unknown error');
        $text = mb_strtolower($message);
        $shown = "Dynadot refused {$command}: {$message}";

        return match (true) {
            str_contains($text, 'could not find domain') => RegistryError::permanent(RegistryError::OBJECT_NOT_FOUND, $shown),
            str_contains($text, 'not available') || str_contains($text, 'already registered') => RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, $shown),
            str_contains($text, 'auth') && str_contains($text, 'code') => RegistryError::permanent(RegistryError::AUTH_CODE_INVALID, $shown),
            str_contains($text, 'balance') || str_contains($text, 'funds') => RegistryError::needsHuman('dynadot_balance', $shown),
            str_contains($text, 'premium') => RegistryError::needsHuman('dynadot_premium', $shown.' Premium names are ordered by hand until checkout handles them.'),
            str_contains($text, 'can not find transferring order') => RegistryError::permanent(RegistryError::OBJECT_NOT_FOUND, $shown),
            str_contains($text, 'api key') || str_contains($text, 'ip ') || str_contains($text, 'not allowed') => RegistryError::needsHuman('dynadot_access', $shown.' (check the API key, and that Dynadot allows this server’s address: '.(string) (config('northname.server.address') ?? 'see infra/hosts.conf').').'),
            str_starts_with($text, 'missing ') => RegistryError::permanent(RegistryError::INVALID_REQUEST, $shown),
            str_contains($text, 'too many request') || str_contains($text, 'rate limit') || str_contains($text, 'busy') => RegistryError::retryable(RegistryError::RATE_LIMITED, $shown, 60),
            default => RegistryError::permanent('dynadot_error', $shown),
        };
    }

    /**
     * One Dynadot request at a time, at most one a second across every worker.
     *
     * @param  Closure(): Response  $request
     */
    private function serialised(Closure $request): Response
    {
        $interval = config()->integer('northname.dynadot.min_interval_ms');
        $wait = config()->integer('northname.dynadot.lock_wait_seconds');

        return Cache::lock(self::LOCK, 60)->block($wait, function () use ($request, $interval): Response {
            $last = Cache::get(self::LAST_CALL);
            $since = is_int($last) ? $this->now() - $last : $interval;

            if ($since < $interval) {
                $this->sleeper->sleep($interval - $since);
            }

            try {
                return $request();
            } finally {
                Cache::put(self::LAST_CALL, $this->now(), 60);
            }
        });
    }

    private function now(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
