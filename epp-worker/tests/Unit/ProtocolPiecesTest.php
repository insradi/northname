<?php

use Northname\EppWorker\Config;
use Northname\EppWorker\Epp\ConnectionFailed;
use Northname\EppWorker\Epp\Frame;
use Northname\EppWorker\Epp\Response;
use Northname\EppWorker\Epp\ResultCodes;
use Northname\EppWorker\Epp\Xml;
use Northname\EppWorker\EppSettings;
use Northname\EppWorker\JobFailure;
use Northname\EppWorker\Log;
use Northname\EppWorker\Node\NodeSignature;
use Northname\EppWorker\StateStore;

it('frames EPP messages with a length that counts its own four bytes (RFC 5734)', function () {
    $frame = Frame::encode('<epp/>');

    expect(strlen($frame))->toBe(10)
        ->and(unpack('N', substr($frame, 0, 4))[1])->toBe(10)
        ->and(Frame::payloadLength(substr($frame, 0, 4)))->toBe(6);
});

it('refuses impossible frame lengths instead of reading forever', function (string $header) {
    expect(fn () => Frame::payloadLength($header))->toThrow(ConnectionFailed::class);
})->with([
    'shorter than its header' => [pack('N', 3)],
    'absurdly large' => [pack('N', 64 * 1024 * 1024)],
    'truncated header' => ['ab'],
]);

it('signs requests exactly as server checks them', function () {
    $body = '{"max":1,"wait_seconds":20}';
    $payload = NodeSignature::requestPayload('post', 'internal/node/v1/jobs/lease', '1789000000', 'abcdefghijklmnop', $body);

    expect($payload)->toBe("POST\n/internal/node/v1/jobs/lease\n1789000000\nabcdefghijklmnop\n".hash('sha256', $body))
        ->and(NodeSignature::sign(TEST_NODE_SECRET, $payload))->toBe(hash_hmac('sha256', $payload, TEST_NODE_SECRET))
        ->and(NodeSignature::verify(TEST_NODE_SECRET, $payload, strtoupper(hash_hmac('sha256', $payload, TEST_NODE_SECRET))))->toBeTrue()
        ->and(NodeSignature::verify(TEST_NODE_SECRET, $payload.'x', hash_hmac('sha256', $payload, TEST_NODE_SECRET)))->toBeFalse();
});

it('escapes every value that goes into EPP XML', function () {
    expect(Xml::escape('a<b>&"c\''))->toBe('a&lt;b&gt;&amp;&quot;c&apos;');
});

it('reads the result code, message and reason of an EPP answer', function () {
    $response = Response::parse(Xml::document('<response><result code="2306"><msg>Parameter value policy error</msg><extValue><value/><reason>Name too short</reason></extValue></result></response>'));

    expect($response->code())->toBe(2306)
        ->and($response->succeeded())->toBeFalse()
        ->and($response->message())->toBe('Parameter value policy error (Name too short)');
});

it('does not trust answers that are not EPP', function (string $xml) {
    expect(fn () => Response::parse($xml))->toThrow(ConnectionFailed::class);
})->with([
    'empty' => [''],
    'not xml' => ['HTTP/1.1 400 Bad Request'],
    'wrong namespace' => ['<epp xmlns="urn:example"><response/></epp>'],
]);

it('maps EPP result codes to what the pipeline should do', function (int $code, string $kind, string $errorCode) {
    $failure = ResultCodes::failure(Response::parse(Xml::document('<response><result code="'.$code.'"><msg>x</msg></result></response>')), 'test');

    expect($failure->kind)->toBe($kind)
        ->and($failure->errorCode)->toBe($errorCode);
})->with([
    'object exists' => [2302, JobFailure::PERMANENT, 'domain_not_available'],
    'object does not exist' => [2303, JobFailure::PERMANENT, 'object_not_found'],
    'wrong auth info' => [2202, JobFailure::PERMANENT, 'auth_code_invalid'],
    'status prohibits' => [2304, JobFailure::PERMANENT, 'status_prohibits_operation'],
    'policy' => [2306, JobFailure::PERMANENT, 'policy_error'],
    'command failed' => [2400, JobFailure::RETRYABLE, 'registry_command_failed'],
    'session closed by server' => [2502, JobFailure::RETRYABLE, 'epp_session_ended'],
    'Traficom idle limit' => [7020, JobFailure::RETRYABLE, 'epp_session_ended'],
    'Traficom maintenance' => [7040, JobFailure::RETRYABLE, 'registry_maintenance'],
    'authentication' => [2200, JobFailure::NEEDS_HUMAN, 'epp_not_authorised'],
    'our syntax error' => [2001, JobFailure::NEEDS_HUMAN, 'epp_request_rejected'],
    'Traficom reused password' => [7030, JobFailure::NEEDS_HUMAN, 'epp_password_reused'],
    'a code nobody expected' => [2999, JobFailure::NEEDS_HUMAN, 'epp_unexpected_result'],
]);

it('reads the worker config and refuses one others can read', function () {
    $dir = temporaryDir();
    $file = $dir.'/staging.env';
    file_put_contents($file, implode("\n", [
        '# Northname EPP worker',
        'NODE_API_URL=http://10.77.0.1:8082/internal/node/v1',
        'NODE_API_SECRET='.TEST_NODE_SECRET,
        'EPP_ENVIRONMENT=test',
        'EPP_CLIENT_CERT=/etc/northname/epp/test/client.crt',
        'EPP_CLIENT_KEY="/etc/northname/epp/test/client.key"',
        'STATE_DIR=/var/lib/northname/epp-worker/staging/',
    ]));
    chmod($file, 0600);

    $config = Config::fromFile($file);

    expect($config->instance)->toBe('staging')
        ->and($config->nodeApiUrl)->toBe('http://10.77.0.1:8082/internal/node/v1/')
        ->and($config->clientKey)->toBe('/etc/northname/epp/test/client.key')
        ->and($config->stateDir)->toBe('/var/lib/northname/epp-worker/staging')
        ->and($config->heartbeatSeconds)->toBe(30);

    chmod($file, 0640);

    expect(fn () => Config::fromFile($file))->toThrow(InvalidArgumentException::class, 'chmod 600');
});

it('refuses a config that could point the worker at the wrong place', function (array $values) {
    expect(fn () => Config::fromArray($values + [
        'NODE_API_URL' => 'http://10.77.0.1:8082/internal/node/v1/',
        'NODE_API_SECRET' => TEST_NODE_SECRET,
        'EPP_ENVIRONMENT' => 'test',
        'EPP_CLIENT_CERT' => '/c',
        'EPP_CLIENT_KEY' => '/k',
        'STATE_DIR' => '/s',
    ]))->toThrow(InvalidArgumentException::class);
})->with([
    'short secret' => [['NODE_API_SECRET' => 'abc']],
    'unknown environment' => [['EPP_ENVIRONMENT' => 'staging']],
    'not a URL' => [['NODE_API_URL' => '10.77.0.1:8082']],
    'missing state dir' => [['STATE_DIR' => '']],
]);

it('only accepts EPP settings that are complete and safe to connect to', function (mixed $epp, bool $accepted) {
    expect(EppSettings::fromHeartbeat($epp) !== null)->toBe($accepted);
})->with([
    'complete' => [['host' => 'epptest.ficora.fi', 'port' => 700, 'username' => 'E1234', 'environment' => 'test'], true],
    'not filled in yet' => [null, false],
    'no username' => [['host' => 'epptest.ficora.fi', 'port' => 700, 'username' => '', 'environment' => 'test'], false],
    'host with a path' => [['host' => 'evil.example/x', 'port' => 700, 'username' => 'E1234', 'environment' => 'test'], false],
    'unknown environment' => [['host' => 'epptest.ficora.fi', 'port' => 700, 'username' => 'E1234', 'environment' => 'dev'], false],
]);

it('keeps its key pair and the EPP password in owner-only files', function () {
    $dir = temporaryDir();
    $store = new StateStore($dir);
    $publicKey = $store->publicKey();

    expect(strlen((string) base64_decode($publicKey, true)))->toBe(SODIUM_CRYPTO_BOX_PUBLICKEYBYTES)
        ->and((new StateStore($dir))->publicKey())->toBe($publicKey)
        ->and(fileperms($dir.'/config.keypair') & 0777)->toBe(0600)
        ->and($store->password())->toBeNull();

    $store->savePassword('s3cret-EPP');

    expect((new StateStore($dir))->password())->toBe('s3cret-EPP')
        ->and(fileperms($dir.'/epp.password') & 0777)->toBe(0600);
});

it('opens only secrets sealed to its own key', function () {
    $store = new StateStore(temporaryDir());
    $sealed = base64_encode(sodium_crypto_box_seal('the password', (string) base64_decode($store->publicKey(), true)));
    $foreign = base64_encode(sodium_crypto_box_seal('the password', sodium_crypto_box_publickey(sodium_crypto_box_keypair())));

    expect($store->openSealed($sealed))->toBe('the password')
        ->and(fn () => $store->openSealed($foreign))->toThrow(JobFailure::class);
});

it('never writes secrets or payloads into a log line', function () {
    $stream = fopen('php://memory', 'w+');
    $log = new Log($stream, 'staging');

    $log->info('job_done', [
        'job' => 'abc',
        'password' => 'hunter2',
        'auth_code' => 'XYZ-123',
        'payload' => 'contact data',
        'lease_token' => str_repeat('a', 64),
        'nested' => ['secret' => 'x'],
        'code' => 'domain_not_available',
    ]);

    $line = json_decode(logText($stream), true);

    expect($line)->toMatchArray(['level' => 'info', 'event' => 'job_done', 'instance' => 'staging', 'job' => 'abc', 'code' => 'domain_not_available'])
        ->and(logText($stream))->not->toContain('hunter2')
        ->not->toContain('XYZ-123')
        ->not->toContain('contact data')
        ->not->toContain('nested');
});
