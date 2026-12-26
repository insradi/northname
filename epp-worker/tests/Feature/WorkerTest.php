<?php

use Northname\EppWorker\Log;
use Northname\EppWorker\Node\NodeApiException;
use Northname\EppWorker\Node\NodeClient;
use Tests\Support\FakeClock;
use Tests\Support\FakeNodeApi;
use Tests\Support\MockEppServer;
use Tests\Support\TestCertificates;

beforeEach(function () {
    $this->api = new FakeNodeApi(TEST_NODE_SECRET);
    $this->clock = new FakeClock;
    $this->log = fopen('php://memory', 'w+');
    $this->config = workerConfig();
    $this->worker = testWorker($this->api, $this->config, $this->clock, $this->log);
});

it('logs in to the mock EPP server, runs domain.check from a leased job and returns the result', function () {
    $epp = new MockEppServer(['taken' => 'varattu.fi']);
    $this->api->epp = mockEppSettings($epp->port);

    $fingerprint = sendPassword($this);
    $secretResult = array_values($this->api->results)[0];

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi', 'varattu.fi']]);
    $this->worker->cycle();

    $login = $epp->events('login')[0];
    $check = $epp->events('check')[0];

    expect($secretResult['status'])->toBe('succeeded')
        ->and($secretResult['result']['fingerprint'])->toBe($fingerprint)
        ->and($login)->toMatchArray(['username' => 'E1234', 'password_ok' => true, 'certificate_ok' => true, 'accepted' => true])
        ->and($login['uris'])->toContain('urn:ietf:params:xml:ns:domain-1.0', 'urn:ietf:params:xml:ns:secDNS-1.1', 'urn:ietf:params:xml:ns:domain-ext-1.0')
        ->and($check['domains'])->toBe(['vapaa.fi', 'varattu.fi'])
        ->and($check['cltrid'])->toStartWith('NN-')
        ->and($this->api->result($job))->toBe([
            'lease_token' => $this->api->result($job)['lease_token'],
            'status' => 'succeeded',
            'result' => ['results' => [
                ['domain' => 'vapaa.fi', 'available' => true, 'premium' => false, 'reason' => null],
                ['domain' => 'varattu.fi', 'available' => false, 'premium' => false, 'reason' => 'In use'],
            ]],
        ]);

    // The next heartbeat tells server the session is up, so it keeps sending jobs.
    $this->clock->advance(31);
    $this->worker->cycle();

    expect(end($this->api->heartbeats)['epp'])->toBe(['connected' => true, 'error' => null])
        ->and(logText($this->log))->not->toContain(EPP_PASSWORD);
});

it('uses one session for many jobs', function () {
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    foreach (['a.fi', 'b.fi', 'c.fi'] as $name) {
        $this->api->queue('domain.check', ['domains' => [$name]]);
        $this->worker->cycle();
    }

    expect($epp->events('login'))->toHaveCount(1)
        ->and($epp->events('check'))->toHaveCount(3)
        ->and(array_unique(array_column($epp->events('check'), 'cltrid')))->toHaveCount(3);
});

it('reports a refused login to server and backs off instead of retrying at once', function () {
    $epp = new MockEppServer(['password' => 'something else']);
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();
    $this->clock->advance(31);
    $this->worker->cycle();

    $heartbeat = end($this->api->heartbeats);

    expect($epp->events('login'))->toHaveCount(1)
        ->and($this->api->result($job)['error'])->toMatchArray(['kind' => 'retryable', 'code' => 'epp_not_connected'])
        ->and($heartbeat['epp']['connected'])->toBeFalse()
        ->and($heartbeat['epp']['error'])->toContain('2200')
        ->and(logText($this->log))->not->toContain(EPP_PASSWORD);
});

it('does not log in without the certificate registered on the account', function () {
    $epp = new MockEppServer(['client' => 'stranger']);
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    expect($epp->events('login')[0])->toMatchArray(['password_ok' => true, 'certificate_ok' => false, 'accepted' => false]);
});

it('never logs in when the settings are for another environment', function () {
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port, 'production');
    sendPassword($this);

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();

    expect($epp->transcript())->toBe([])
        ->and($this->api->result($job)['error'])->toMatchArray(['kind' => 'needs_human', 'code' => 'node_environment_mismatch']);
});

it('never connects to a host outside its allow-list, even with the right environment', function () {
    $this->config = workerConfig(['EPP_ALLOWED_HOSTS' => 'epptest.ficora.fi']);
    $this->worker = testWorker($this->api, $this->config, $this->clock, $this->log);
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();
    $this->clock->advance(31);
    $this->worker->cycle();

    expect($epp->transcript())->toBe([])
        ->and($this->api->result($job)['error'])->toMatchArray(['kind' => 'needs_human', 'code' => 'epp_host_not_allowed'])
        ->and(end($this->api->heartbeats)['epp']['error'])->toContain('only connects to epptest.ficora.fi');
});

it('waits for the password before it tries to connect', function () {
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port);

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();

    expect($epp->transcript())->toBe([])
        ->and($this->api->result($job)['error'])->toMatchArray(['kind' => 'retryable', 'code' => 'epp_password_missing'])
        ->and($this->api->heartbeats[0]['epp']['connected'])->toBeFalse();
});

it('passes the registry verdict on as the right kind of failure', function () {
    $epp = new MockEppServer(['check-code' => 2400]);
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();

    expect($this->api->result($job)['error'])->toMatchArray(['kind' => 'retryable', 'code' => 'registry_command_failed', 'retry_after' => 60]);
});

it('logs in again after Traficom ends an idle session', function () {
    $epp = new MockEppServer(['check-code' => 7020]);
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $first = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();
    $second = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();

    expect($this->api->result($first)['error']['code'])->toBe('epp_session_ended')
        ->and($this->api->result($second)['error']['code'])->toBe('epp_session_ended')
        ->and($epp->events('login'))->toHaveCount(2);
});

it('reconnects when the connection breaks in the middle of a command', function () {
    $epp = new MockEppServer(['close-after' => 1]);
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();

    expect($this->api->result($job)['error'])->toMatchArray(['kind' => 'retryable', 'code' => 'epp_connection_lost'])
        ->and($epp->events('dropped'))->toHaveCount(1);

    // A broken connection isn't a refused login, so there is no back-off: the next job logs in again and works.
    $next = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();

    expect($this->api->result($next)['status'])->toBe('succeeded')
        ->and($epp->events('login'))->toHaveCount(2);
});

it('says hello when the session has been quiet, so Traficom does not cut it', function () {
    $this->config = workerConfig(['EPP_KEEPALIVE_SECONDS' => '5']);
    $this->worker = testWorker($this->api, $this->config, $this->clock, $this->log);
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $this->clock->advance(6);
    $this->worker->cycle();

    expect($epp->events('hello'))->toHaveCount(1)
        ->and($epp->events('login'))->toHaveCount(1);
});

it('says plainly that Traficom cannot list domains, without touching the registry', function () {
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $job = $this->api->queue('domain.list', []);
    $this->worker->cycle();

    expect($this->api->result($job)['error'])->toMatchArray(['kind' => 'needs_human', 'code' => 'command_not_supported'])
        ->and($epp->events('unimplemented'))->toBe([]);
});

it('does not run a job nobody waits for any more', function () {
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']], deadline: gmdate('Y-m-d\TH:i:s\Z', time() - 1));
    $this->worker->cycle();

    expect($this->api->result($job))->toBeNull()
        ->and($epp->events('check'))->toBe([]);
});

it('retries a result report that did not reach server, with a new nonce each time', function () {
    $epp = new MockEppServer;
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    $this->api->failResults = 2;
    $job = $this->api->queue('domain.check', ['domains' => ['vapaa.fi']]);
    $this->worker->cycle();

    expect($this->api->result($job)['status'])->toBe('succeeded')
        ->and(array_filter($this->api->requests, fn (string $endpoint): bool => str_ends_with($endpoint, '/result')))->toHaveCount(4)
        ->and($this->clock->slept)->toHaveCount(2);
});

it('ignores answers from server that are not signed with the shared secret', function (string $tamper, string $message) {
    $this->api->tamper = $tamper;
    $client = new NodeClient($this->config, $this->api, $this->clock, new Log($this->log));

    expect(fn () => $client->lease(1, 0))->toThrow(NodeApiException::class, $message);
})->with([
    'wrong secret' => ['signature', 'did not verify'],
    'no signature' => ['unsigned', 'Unsigned answer'],
]);

it('checks its own config, certificate and key without printing secrets', function () {
    $dir = temporaryDir();
    $file = $dir.'/staging.env';
    $certificates = TestCertificates::get();
    file_put_contents($file, implode("\n", [
        'NODE_API_URL=http://10.77.0.1:8082/internal/node/v1/',
        'NODE_API_SECRET='.TEST_NODE_SECRET,
        'EPP_ENVIRONMENT=test',
        'EPP_CLIENT_CERT='.$certificates->path('client.crt'),
        'EPP_CLIENT_KEY='.$certificates->path('client.key'),
        'STATE_DIR='.$dir.'/state',
    ]));
    chmod($file, 0600);

    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 2).'/bin/epp-worker').' check-config --config='.escapeshellarg($file).' 2>&1', $output, $code);

    expect($code)->toBe(0)
        ->and(implode("\n", $output))->toContain('environment test')
        ->not->toContain(TEST_NODE_SECRET);
});
