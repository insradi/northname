<?php

use Northname\EppWorker\Cli;
use Northname\EppWorker\Config;
use Northname\EppWorker\Log;
use Northname\EppWorker\Worker;
use Tests\Support\FakeClock;
use Tests\Support\FakeNodeApi;
use Tests\Support\TestCertificates;

const TEST_NODE_SECRET = '5f0c9a1d2e3b4c5d6e7f8091a2b3c4d5e6f708192a3b4c5d6e7f8091a2b3c4d5';

const EPP_PASSWORD = 'correct horse battery';

/**
 * The first heartbeat publishes the worker's key; then staff "enter" the password, which arrives sealed and logs the
 * worker in. $test is the running test with api and worker set.
 */
function sendPassword(object $test, string $password = EPP_PASSWORD): string
{
    $test->worker->heartbeat();
    $heartbeats = $test->api->heartbeats;
    $secret = $test->api->queueSecret((string) end($heartbeats)['config_public_key'], $password);
    $test->worker->cycle();

    return $secret['fingerprint'];
}

/**
 * Queue one job and run one worker round; returns the result body server received.
 *
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>|null
 */
function runJob(object $test, string $command, array $payload): ?array
{
    $id = $test->api->queue($command, $payload);
    $test->worker->cycle();

    return $test->api->result($id);
}

/**
 * A registrant contact as server sends it: the Finnish company from Traficom's own documentation.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fiCompany(int $contactId = 42, array $overrides = []): array
{
    return array_replace([
        'contact_id' => $contactId,
        'type' => 'organization',
        'name' => 'Testi Oy',
        'first_name' => null,
        'last_name' => null,
        'registry_handle' => null,
        'organization' => 'Testi Oy',
        'registration_number' => '2834721-7',
        'email' => 'test@northname.example',
        'phone' => '+358401234567',
        'address' => ['line1' => 'Testikatu 1', 'line2' => null, 'city' => 'Helsinki', 'postal_code' => '00100', 'state' => null, 'country_code' => 'FI'],
        'registry_data' => new stdClass,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fiPerson(int $contactId = 43, array $overrides = []): array
{
    return array_replace([
        'contact_id' => $contactId,
        'type' => 'person',
        'name' => 'Etunimi Sukunimi',
        'first_name' => 'Etunimi',
        'last_name' => 'Sukunimi',
        'registry_handle' => null,
        'organization' => null,
        'registration_number' => null,
        'email' => 'test@northname.example',
        'phone' => '+358401234567',
        'address' => ['line1' => 'Testikatu 2', 'line2' => null, 'city' => 'Helsinki', 'postal_code' => '00100', 'state' => null, 'country_code' => 'FI'],
        'registry_data' => ['fi_identity' => '031294-311W'],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $registrant
 * @return array<string, mixed>
 */
function contactSet(array $registrant): array
{
    return ['registrant' => $registrant, 'admin' => null, 'tech' => null, 'billing' => null];
}

/**
 * The shared server ↔ node schemas: shipped into the project root by `northname push`, or next to it on the PC.
 */
function protocolDir(): string
{
    foreach ([dirname(__DIR__).'/protocol', dirname(__DIR__, 2).'/protocol'] as $dir) {
        if (is_dir($dir)) {
            return $dir;
        }
    }

    throw new RuntimeException('The /protocol schemas were not found.');
}

function temporaryDir(): string
{
    $dir = sys_get_temp_dir().'/epp-worker-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    return $dir;
}

/**
 * @param  array<string, string>  $overrides
 */
function workerConfig(array $overrides = []): Config
{
    $certificates = TestCertificates::get();

    return Config::fromArray($overrides + [
        'NODE_API_URL' => 'http://10.77.0.1:8082/internal/node/v1/',
        'NODE_API_SECRET' => TEST_NODE_SECRET,
        'EPP_ENVIRONMENT' => 'test',
        'EPP_CLIENT_CERT' => $certificates->path('client.crt'),
        'EPP_CLIENT_KEY' => $certificates->path('client.key'),
        'EPP_CA_FILE' => $certificates->path('ca.crt'),
        'STATE_DIR' => temporaryDir(),
        'EPP_TIMEOUT_SECONDS' => '10',
    ], 'staging');
}

/**
 * A worker wired like production, but talking to the in-memory server API and a clock that never really sleeps.
 *
 * @param  resource  $logStream
 */
function testWorker(FakeNodeApi $api, Config $config, FakeClock $clock, $logStream): Worker
{
    return Cli::worker($config, $api, $clock, new Log($logStream, $config->instance));
}

/**
 * EPP settings as server sends them in the heartbeat, pointing at the mock server.
 *
 * @return array<string, mixed>
 */
function mockEppSettings(int $port, string $environment = 'test'): array
{
    return ['host' => '127.0.0.1', 'port' => $port, 'registrar_id' => 'E1234', 'username' => 'E1234', 'environment' => $environment];
}

/**
 * @param  resource  $stream
 */
function logText($stream): string
{
    rewind($stream);

    return (string) stream_get_contents($stream);
}
