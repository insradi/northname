<?php

namespace Northname\EppWorker\Node;

use JsonException;
use Northname\EppWorker\Clock;
use Northname\EppWorker\Config;
use Northname\EppWorker\Log;
use stdClass;

/**
 * Server's internal node API, through the WireGuard tunnel (docs/node-protocol.md §2–4).
 *
 * Every request is signed with a fresh nonce, and every answer has to carry a valid server signature before it is
 * believed: a job or a setting that arrives unsigned is thrown away.
 */
final class NodeClient
{
    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_DUPLICATE = 'duplicate';

    public const RESULT_UNKNOWN_JOB = 'unknown_job';

    public const RESULT_LEASE_LOST = 'lease_lost';

    public const RESULT_INVALID = 'invalid';

    public const RESULT_GAVE_UP = 'gave_up';

    public function __construct(
        private readonly Config $config,
        private readonly HttpTransport $http,
        private readonly Clock $clock,
        private readonly Log $log,
    ) {}

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function heartbeat(array $state): array
    {
        $response = $this->call('heartbeat', $state, $this->config->httpTimeoutSeconds);

        if ($response['status'] !== 200) {
            throw new NodeApiException("Heartbeat refused with HTTP {$response['status']}.");
        }

        return $response['data'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lease(int $max, int $waitSeconds): array
    {
        $response = $this->call('jobs/lease', ['max' => $max, 'wait_seconds' => $waitSeconds], $waitSeconds + $this->config->httpTimeoutSeconds);

        if ($response['status'] !== 200) {
            throw new NodeApiException("Lease refused with HTTP {$response['status']}.");
        }

        $jobs = [];

        foreach (is_array($response['data']['jobs'] ?? null) ? $response['data']['jobs'] : [] as $job) {
            if (is_array($job) && is_string($job['id'] ?? null) && is_string($job['command'] ?? null) && is_string($job['lease_token'] ?? null)) {
                /** @var array<string, mixed> $job */
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    /**
     * Hand one registry poll message to server. Only when server has it (accepted or duplicate) may the worker
     * acknowledge it at the registry.
     *
     * @param  array<string, mixed>  $message  poll-message.request.schema.json
     */
    public function pollMessage(array $message): bool
    {
        $response = $this->call('poll-messages', $message, $this->config->httpTimeoutSeconds);

        return $response['status'] === 200 && in_array($response['data']['status'] ?? null, ['accepted', 'duplicate'], true);
    }

    /**
     * Report a job's result. Network errors and 5xx are retried with a new nonce until the lease runs out; after
     * that the result is worthless to server, so the worker lets it go (node protocol §4).
     *
     * @param  array<string, mixed>  $body
     */
    public function reportResult(string $jobId, array $body, float $leaseExpiresAt): string
    {
        $delay = 1.0;

        while (true) {
            try {
                $response = $this->call('jobs/'.rawurlencode($jobId).'/result', $body, $this->config->httpTimeoutSeconds);

                $outcome = match (true) {
                    $response['status'] === 200 => ($response['data']['status'] ?? '') === 'duplicate' ? self::RESULT_DUPLICATE : self::RESULT_ACCEPTED,
                    $response['status'] === 404 => self::RESULT_UNKNOWN_JOB,
                    $response['status'] === 409 => self::RESULT_LEASE_LOST,
                    $response['status'] === 422 => self::RESULT_INVALID,
                    default => null,
                };

                if ($outcome !== null) {
                    return $outcome;
                }

                $problem = "HTTP {$response['status']}";
            } catch (NodeApiException $exception) {
                $problem = $exception->getMessage();
            }

            if ($this->clock->now() + $delay >= $leaseExpiresAt) {
                $this->log->warning('result_given_up', ['job' => $jobId, 'reason' => $problem]);

                return self::RESULT_GAVE_UP;
            }

            $this->log->warning('result_retry', ['job' => $jobId, 'reason' => $problem]);
            $this->clock->sleep($delay);
            $delay = min($delay * 2, 10.0);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, data: array<string, mixed>}
     */
    private function call(string $endpoint, array $data, int $timeoutSeconds): array
    {
        $url = $this->config->nodeApiUrl.$endpoint;
        $path = (string) parse_url($url, PHP_URL_PATH);
        $body = json_encode($data === [] ? new stdClass : $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $timestamp = (string) (int) $this->clock->now();
        $nonce = bin2hex(random_bytes(16));

        $response = $this->http->post($url, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            NodeSignature::HEADER_TIMESTAMP => $timestamp,
            NodeSignature::HEADER_NONCE => $nonce,
            NodeSignature::HEADER_SIGNATURE => NodeSignature::sign(
                $this->config->nodeApiSecret,
                NodeSignature::requestPayload('POST', $path, $timestamp, $nonce, $body),
            ),
        ], $body, $timeoutSeconds);

        $signature = $response->header(NodeSignature::HEADER_RESPONSE_SIGNATURE);

        if ($signature === null) {
            // Server signs everything that passed its checks. Unsigned answers are its refusals (401 bad signature or
            // clock, 404 not through the internal vhost, 503 no secret) or something in between that isn't server.
            throw new NodeApiException(match ($response->status) {
                401 => 'Server refused the request signature (check NODE_API_SECRET and the clock).',
                404 => 'The node API is not reachable at this address (HTTP 404 without a signature).',
                503 => 'Server has no node API secret configured.',
                default => "Unsigned answer from server (HTTP {$response->status}); ignored.",
            });
        }

        if (! NodeSignature::verify($this->config->nodeApiSecret, NodeSignature::responsePayload($response->status, $nonce, $response->body), $signature)) {
            throw new NodeApiException('The server signature did not verify; answer ignored.');
        }

        try {
            $decoded = $response->body === '' ? [] : json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NodeApiException("Server sent something that isn't JSON (HTTP {$response->status}).");
        }

        /** @var array<string, mixed> $data */
        $data = is_array($decoded) ? $decoded : [];

        return ['status' => $response->status, 'data' => $data];
    }
}
