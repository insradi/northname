<?php

namespace Tests\Support;

use App\Node\NodeSignature;
use App\Registry\Data\DsData;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\TransferRequest;
use App\Registry\Fake\FakeBackend;
use App\Registry\Node\NodeWire;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/**
 * The EPP worker on node, simulated: speaks the real signed protocol over HTTP to the app under test and runs EPP
 * commands against a FakeBackend instead of Traficom. Reference behaviour for the real worker (P25/P26).
 */
final class SimulatedNodeWorker
{
    public readonly string $publicKey;

    /** @var array<string, string> Secrets opened from sealed config jobs */
    public array $secrets = [];

    /** @var list<array{command: string, payload: array<string, mixed>}> */
    public array $received = [];

    /** Confirm config secrets with a wrong fingerprint (tampering test). */
    public bool $tamperFingerprints = false;

    private readonly string $keyPair;

    /**
     * @param  TestCase|object  $test  The running test case, or Pest's test() proxy that forwards to it
     */
    public function __construct(
        private readonly object $test,
        public readonly FakeBackend $registry,
        public string $environment = 'test',
    ) {
        $this->keyPair = sodium_crypto_box_keypair();
        $this->publicKey = base64_encode(sodium_crypto_box_publickey($this->keyPair));
    }

    public function heartbeat(bool $connected = true): TestResponse
    {
        return $this->post('/internal/node/v1/heartbeat', [
            'worker_version' => 'simulated-1',
            'environment' => $this->environment,
            'epp' => ['connected' => $connected, 'error' => $connected ? null : 'Login refused'],
            'config_public_key' => $this->publicKey,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lease(int $max = 10): array
    {
        $response = $this->post('/internal/node/v1/jobs/lease', ['max' => $max, 'wait_seconds' => 0]);
        $response->assertOk();

        return $response->json('jobs');
    }

    /**
     * One round of the worker loop: lease what is waiting, run it, report each result.
     */
    public function work(): int
    {
        $jobs = $this->lease();

        foreach ($jobs as $job) {
            $this->post("/internal/node/v1/jobs/{$job['id']}/result", ['lease_token' => $job['lease_token']] + $this->run($job))
                ->assertOk();
        }

        return count($jobs);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastPayload(string $command): ?array
    {
        foreach (array_reverse($this->received) as $message) {
            if ($message['command'] === $command) {
                return $message['payload'];
            }
        }

        return null;
    }

    /**
     * A signed POST. Every part of the signature can be overridden to test rejections.
     *
     * @param  array<string, mixed>  $data
     */
    public function post(string $path, array $data, ?string $nonce = null, ?int $timestamp = null, ?string $secret = null): TestResponse
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR);
        $timestamp = (string) ($timestamp ?? now()->getTimestamp());
        $nonce ??= bin2hex(random_bytes(12));
        $secret ??= (string) config('northname.node_api.secret');

        $response = $this->test->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_NODE_TIMESTAMP' => $timestamp,
            'HTTP_X_NODE_NONCE' => $nonce,
            'HTTP_X_NODE_SIGNATURE' => NodeSignature::sign($secret, NodeSignature::requestPayload('POST', $path, $timestamp, $nonce, $body)),
            'NORTHNAME_NODE_API' => '1',
        ], $body);

        $signature = $response->headers->get(NodeSignature::HEADER_RESPONSE_SIGNATURE);

        if ($signature !== null) {
            Assert::assertSame(
                NodeSignature::sign($secret, NodeSignature::responsePayload($response->getStatusCode(), $nonce, (string) $response->getContent())),
                $signature,
                'The server response signature does not verify.',
            );
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function run(array $job): array
    {
        $command = (string) $job['command'];
        $p = (array) $job['payload'];
        $this->received[] = ['command' => $command, 'payload' => $p];

        try {
            $result = match ($command) {
                'config.set_secret' => $this->setSecret($p),
                'domain.check' => NodeWire::availabilityToWire($this->registry->check($p['domains'])),
                'domain.create' => NodeWire::domainInfoToWire($this->registry->register(new RegisterRequest(
                    $p['domain'], $p['years'], NodeWire::contactSetFromWire($p['contacts']), NodeWire::nameserversFromWire($p['nameservers']),
                ))) + ['contact_handles' => $this->contactHandles($p['contacts'])],
                'domain.renew' => NodeWire::domainInfoToWire($this->registry->renew($p['domain'], $p['years'], CarbonImmutable::parse($p['current_expiry']))),
                'domain.transfer' => NodeWire::transferInfoToWire($this->registry->transfer(new TransferRequest(
                    $p['domain'], $p['auth_code'], $p['years'], $p['contacts'] === null ? null : NodeWire::contactSetFromWire($p['contacts']),
                ))),
                'domain.transfer_status' => NodeWire::transferInfoToWire($this->registry->transferStatus($p['domain'])),
                'domain.info' => NodeWire::domainInfoToWire($this->registry->info($p['domain'])),
                'domain.update_nameservers' => $this->done(fn () => $this->registry->setNameservers($p['domain'], NodeWire::nameserversFromWire($p['nameservers']))),
                'domain.update_contacts' => $this->done(fn () => $this->registry->setContacts($p['domain'], NodeWire::contactSetFromWire($p['contacts'])))
                    + ['contact_handles' => $this->contactHandles($p['contacts'])],
                'domain.change_holder' => [
                    'state' => $this->registry->changeHolder($p['domain'], NodeWire::contactSetFromWire($p['contacts']), $p['holder_key'])->value,
                    'contact_handles' => $this->contactHandles($p['contacts']),
                ],
                'domain.add_ds' => $this->done(fn () => $this->registry->addDs($p['domain'], DsData::fromMixed($p['ds']))),
                'domain.remove_ds' => $this->done(fn () => $this->registry->removeDs($p['domain'], DsData::fromMixed($p['ds']))),
                'domain.set_lock' => $this->done(fn () => $this->registry->setLock($p['domain'], $p['locked'])),
                'domain.auth_code' => ['auth_code' => $this->registry->authCode($p['domain'])],
                'domain.list' => ['domains' => array_map(NodeWire::domainInfoToWire(...), $this->registry->listDomains())],
            };

            return ['status' => 'succeeded', 'result' => $result];
        } catch (RegistryError $error) {
            return ['status' => 'failed', 'error' => [
                'kind' => $error->kind->value,
                'code' => $error->errorCode,
                'message' => $error->getMessage(),
                'retry_after' => $error->retryAfterSeconds,
            ]];
        }
    }

    /**
     * Like Traficom, the registry picks the contact IDs: the known one is reused, a new contact gets C5000000+id.
     *
     * @param  array<string, mixed>  $contacts
     * @return list<array{contact_id: int, handle: string}>
     */
    private function contactHandles(array $contacts): array
    {
        $registrant = (array) ($contacts['registrant'] ?? []);

        if (! is_int($registrant['contact_id'] ?? null)) {
            return [];
        }

        return [[
            'contact_id' => $registrant['contact_id'],
            'handle' => is_string($registrant['registry_handle'] ?? null) ? $registrant['registry_handle'] : 'C'.(5000000 + $registrant['contact_id']),
        ]];
    }

    /**
     * @return array<string, never>
     */
    private function done(callable $change): array
    {
        $change();

        return [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function setSecret(array $payload): array
    {
        $plain = sodium_crypto_box_seal_open((string) base64_decode((string) $payload['sealed'], true), $this->keyPair);

        if ($plain === false) {
            throw RegistryError::permanent('cannot_decrypt', 'The sealed secret could not be opened with this worker\'s key.');
        }

        $this->secrets[(string) $payload['key']] = $plain;
        $fingerprint = substr(hash('sha256', $payload['salt'].$plain), 0, 16);

        return [
            'key' => $payload['key'],
            'fingerprint' => $this->tamperFingerprints ? strrev($fingerprint) : $fingerprint,
            'applied_at' => now()->toIso8601String(),
        ];
    }
}
