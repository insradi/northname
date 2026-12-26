<?php

namespace Tests\Support;

use Northname\EppWorker\Node\HttpResponse;
use Northname\EppWorker\Node\HttpTransport;
use Northname\EppWorker\Node\NodeApiException;
use Northname\EppWorker\Node\NodeSignature;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;

/**
 * Plays server's internal node API in memory. It checks every request the way server does (signature, timestamp,
 * single-use nonce) and against the JSON Schemas in /protocol, so a worker that passes these tests speaks the same
 * protocol as the real server. Answers are signed like server's.
 */
final class FakeNodeApi implements HttpTransport
{
    public const SCHEMA_BASE = 'https://northname.example/protocol/node/v1/';

    /** @var array<string, mixed>|null */
    public ?array $epp = null;

    /** @var list<array<string, mixed>> */
    public array $heartbeats = [];

    /** @var array<string, array<string, mixed>> Result bodies by job ID */
    public array $results = [];

    /** @var list<array<string, mixed>> */
    private array $queue = [];

    /** @var array<string, string> Command by job ID */
    private array $commands = [];

    /** @var array<string, true> */
    private array $nonces = [];

    /** @var array<string, array<string, mixed>> Poll messages server has stored, by message ID */
    public array $pollMessages = [];

    public bool $refusePollMessages = false;

    /** Answer this many result reports with an unsigned 502 first. */
    public int $failResults = 0;

    /** 'signature' signs answers with the wrong secret; 'unsigned' leaves the signature out. */
    public ?string $tamper = null;

    /** @var list<string> */
    public array $requests = [];

    private Validator $validator;

    public function __construct(private readonly string $secret)
    {
        $this->validator = new Validator;
        $this->validator->resolver()->registerPrefix(self::SCHEMA_BASE, protocolDir().'/');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function queue(string $command, array $payload, ?string $deadline = null, ?string $leaseExpires = null): string
    {
        // Test payloads must be ones server could really send.
        if (str_starts_with($command, 'domain.')) {
            $this->validate((string) json_encode($payload === [] ? new stdClass : $payload), "commands.schema.json#/\$defs/{$command}.payload");
        }

        $id = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFF), random_int(0, 0xFFF), random_int(0, 0xFFF), random_int(0, 0xFFFFFFFFFFFF));
        $this->commands[$id] = $command;
        $this->queue[] = [
            'id' => $id,
            'kind' => str_starts_with($command, 'config.') ? 'config' : 'epp',
            'command' => $command,
            'payload' => $payload,
            'lease_token' => bin2hex(random_bytes(32)),
            'lease_expires_at' => $leaseExpires ?? gmdate('Y-m-d\TH:i:s\Z', time() + 120),
            'deadline_at' => $deadline ?? gmdate('Y-m-d\TH:i:s\Z', time() + 30),
        ];

        return $id;
    }

    /**
     * What server does in Settings → Registries: seal the password to the worker's key and remember the fingerprint.
     *
     * @return array{id: string, fingerprint: string}
     */
    public function queueSecret(string $publicKey, string $password): array
    {
        $salt = bin2hex(random_bytes(16));
        $id = $this->queue('config.set_secret', [
            'key' => 'fi_epp_password',
            'salt' => $salt,
            'sealed' => base64_encode(sodium_crypto_box_seal($password, (string) base64_decode($publicKey, true))),
        ]);

        return ['id' => $id, 'fingerprint' => substr(hash('sha256', $salt.$password), 0, 16)];
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $endpoint = substr($path, strlen('/internal/node/v1/'));
        $this->requests[] = $endpoint;

        $timestamp = $headers[NodeSignature::HEADER_TIMESTAMP] ?? '';
        $nonce = $headers[NodeSignature::HEADER_NONCE] ?? '';
        $signature = $headers[NodeSignature::HEADER_SIGNATURE] ?? '';

        if (abs(time() - (int) $timestamp) > 300 || preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) !== 1) {
            throw new RuntimeException("Bad timestamp or nonce on {$endpoint}.");
        }

        if (isset($this->nonces[$nonce])) {
            throw new RuntimeException("Nonce reused on {$endpoint}.");
        }

        $this->nonces[$nonce] = true;

        if (! hash_equals(NodeSignature::sign($this->secret, NodeSignature::requestPayload('POST', $path, $timestamp, $nonce, $body)), $signature)) {
            throw new RuntimeException("Bad request signature on {$endpoint}.");
        }

        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);

        if ($endpoint === 'heartbeat') {
            $this->validate($body, 'heartbeat.request.schema.json');
            $this->heartbeats[] = $data;

            return $this->answer(200, ['server_time' => gmdate('c'), 'epp' => $this->epp, 'pending_jobs' => count($this->queue)], $nonce);
        }

        if ($endpoint === 'jobs/lease') {
            $this->validate($body, 'lease.request.schema.json');
            $jobs = array_splice($this->queue, 0, (int) $data['max']);

            return $this->answer(200, ['jobs' => $jobs], $nonce);
        }

        if ($endpoint === 'poll-messages') {
            $this->validate($body, 'poll-message.request.schema.json');

            if ($this->refusePollMessages) {
                return new HttpResponse(503, [], 'Service Unavailable');
            }

            $duplicate = isset($this->pollMessages[$data['message_id']]);
            $this->pollMessages[$data['message_id']] = $data;

            return $this->answer(200, ['status' => $duplicate ? 'duplicate' : 'accepted'], $nonce);
        }

        if (preg_match('#^jobs/([0-9a-f-]{36})/result$#', $endpoint, $match) === 1) {
            if ($this->failResults > 0) {
                $this->failResults--;

                return new HttpResponse(502, [], 'Bad Gateway');
            }

            $this->validate($body, 'result.request.schema.json');

            if (($data['status'] ?? null) === 'succeeded') {
                $this->validate(json_encode($data['result']), 'commands.schema.json#/$defs/'.$this->commands[$match[1]].'.result');
            }

            $duplicate = isset($this->results[$match[1]]);
            $this->results[$match[1]] = $data;

            return $this->answer(200, ['status' => $duplicate ? 'duplicate' : 'accepted'], $nonce);
        }

        throw new NodeApiException("Unknown endpoint {$endpoint}.");
    }

    /**
     * @return array<string, mixed>|null
     */
    public function result(string $jobId): ?array
    {
        return $this->results[$jobId] ?? null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function answer(int $status, array $data, string $nonce): HttpResponse
    {
        $body = (string) json_encode($data, JSON_UNESCAPED_SLASHES);

        if ($this->tamper === 'unsigned') {
            return new HttpResponse($status, [], $body);
        }

        $secret = $this->tamper === 'signature' ? str_repeat('0', 64) : $this->secret;

        return new HttpResponse($status, [
            NodeSignature::HEADER_RESPONSE_SIGNATURE => NodeSignature::sign($secret, NodeSignature::responsePayload($status, $nonce, $body)),
        ], $body);
    }

    private function validate(string $json, string $schema): void
    {
        $result = $this->validator->validate(json_decode($json), self::SCHEMA_BASE.$schema);

        if (! $result->isValid()) {
            throw new RuntimeException("The worker sent something {$schema} doesn't allow: ".json_encode((new ErrorFormatter)->format($result->error())));
        }
    }
}
