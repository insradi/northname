<?php

use App\Enums\NodeJobKind;
use App\Enums\NodeJobStatus;
use App\Models\AuditLog;
use App\Models\NodeStatus;
use App\Models\User;
use App\Node\NodeJobBroker;
use App\Registry\Fake\FakeBackend;
use App\Settings\SettingsRepository;
use Illuminate\Support\Str;
use Tests\Support\SimulatedNodeWorker;

function nodeWorker(): SimulatedNodeWorker
{
    return new SimulatedNodeWorker(test(), new FakeBackend);
}

it('is not reachable through the public sites', function () {
    $this->postJson('/internal/node/v1/heartbeat', ['worker_version' => 'x'])->assertNotFound();
});

it('rejects unsigned, wrongly signed, stale and replayed requests', function () {
    $worker = nodeWorker();
    $body = ['worker_version' => 'simulated-1', 'epp' => ['connected' => true]];

    $this->call('POST', '/internal/node/v1/heartbeat', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'NORTHNAME_NODE_API' => '1',
    ], (string) json_encode($body))->assertUnauthorized();

    $worker->post('/internal/node/v1/heartbeat', $body, secret: str_repeat('1', 64))->assertUnauthorized();
    $worker->post('/internal/node/v1/heartbeat', $body, timestamp: now()->subMinutes(10)->getTimestamp())->assertUnauthorized();

    $nonce = Str::random(24);
    $worker->post('/internal/node/v1/heartbeat', $body, nonce: $nonce)->assertOk();
    $worker->post('/internal/node/v1/heartbeat', $body, nonce: $nonce)->assertUnauthorized();
});

it('refuses everything while NODE_API_SECRET is not configured', function () {
    config(['northname.node_api.secret' => null]);

    nodeWorker()->post('/internal/node/v1/heartbeat', ['worker_version' => 'x'], secret: str_repeat('0', 64))
        ->assertStatus(503);
});

it('records heartbeats, signs the response and hands the worker its EPP connection settings', function () {
    $settings = app(SettingsRepository::class);
    $settings->set('registries', 'fi_epp_registrar_id', 'NN-REG-1', null);
    $settings->set('registries', 'fi_epp_username', 'northname-epp', null);
    $worker = nodeWorker();

    $response = $worker->heartbeat()->assertOk();
    $status = NodeStatus::current();

    expect($response->headers->get('X-Server-Signature'))->not->toBeNull()
        ->and($response->json('epp'))->toBe([
            'host' => 'epp.domain.fi',
            'port' => 700,
            'registrar_id' => 'NN-REG-1',
            'username' => 'northname-epp',
            'environment' => 'test',
        ])
        ->and($status?->isOnline())->toBeTrue()
        ->and($status?->environment)->toBe('test')
        ->and($status?->epp_connected)->toBeTrue()
        ->and($status?->config_public_key)->toBe($worker->publicKey);
});

it('sends no EPP settings while they are incomplete', function () {
    expect(nodeWorker()->heartbeat()->assertOk()->json('epp'))->toBeNull();
});

it('leases a job once, takes one result per lease and rejects wrong tokens', function () {
    $worker = nodeWorker();
    $job = app(NodeJobBroker::class)->create(NodeJobKind::Epp, 'domain.info', ['domain' => 'a.fi'], 'a.fi', 600);

    $leased = $worker->lease();

    expect($leased)->toHaveCount(1)
        ->and($leased[0]['id'])->toBe($job->uuid)
        ->and($leased[0]['command'])->toBe('domain.info')
        ->and($leased[0]['payload'])->toBe(['domain' => 'a.fi'])
        ->and($worker->lease())->toBe([]);

    $url = "/internal/node/v1/jobs/{$job->uuid}/result";
    $failure = [
        'lease_token' => $leased[0]['lease_token'],
        'status' => 'failed',
        'error' => ['kind' => 'permanent', 'code' => 'object_not_found', 'message' => 'a.fi is not in this registrar account.'],
    ];

    $worker->post($url, ['lease_token' => str_repeat('0', 64), 'status' => 'succeeded', 'result' => []])->assertStatus(409);
    $worker->post($url, $failure)->assertOk()->assertJson(['status' => 'accepted']);
    $worker->post($url, $failure)->assertOk()->assertJson(['status' => 'duplicate']);
    $worker->post('/internal/node/v1/jobs/'.Str::uuid().'/result', $failure)->assertNotFound();

    $job->refresh();

    expect($job->status)->toBe(NodeJobStatus::Failed)
        ->and($job->error_kind)->toBe('permanent')
        ->and($job->error_code)->toBe('object_not_found');
});

it('validates results', function () {
    $worker = nodeWorker();
    $job = app(NodeJobBroker::class)->create(NodeJobKind::Epp, 'domain.info', ['domain' => 'a.fi'], 'a.fi', 600);
    $token = $worker->lease()[0]['lease_token'];

    $worker->post("/internal/node/v1/jobs/{$job->uuid}/result", ['lease_token' => $token, 'status' => 'failed'])
        ->assertStatus(422);
});

it('never hands out a create command again after its lease ran out, but still takes the late result', function () {
    $worker = nodeWorker();
    $job = app(NodeJobBroker::class)->create(NodeJobKind::Epp, 'domain.create', ['domain' => 'x.fi'], 'x.fi', 600);
    $leased = $worker->lease();

    $this->travel(3)->minutes();

    expect($worker->lease())->toBe([])
        ->and($job->fresh()?->status)->toBe(NodeJobStatus::Expired)
        ->and($job->fresh()?->error_code)->toBe('lease_timeout');

    $worker->post("/internal/node/v1/jobs/{$job->uuid}/result", ['lease_token' => $leased[0]['lease_token'], 'status' => 'succeeded', 'result' => ['domain' => 'x.fi']])
        ->assertOk()
        ->assertJson(['status' => 'accepted']);

    expect($job->fresh()?->status)->toBe(NodeJobStatus::Completed);
});

it('hands out a read-only command again after its lease ran out', function () {
    $worker = nodeWorker();
    $job = app(NodeJobBroker::class)->create(NodeJobKind::Epp, 'domain.info', ['domain' => 'y.fi'], 'y.fi', 600);
    $first = $worker->lease();

    $this->travel(3)->minutes();
    $second = $worker->lease();

    expect($second)->toHaveCount(1)
        ->and($second[0]['id'])->toBe($job->uuid)
        ->and($second[0]['lease_token'])->not->toBe($first[0]['lease_token'])
        ->and($job->fresh()?->attempts)->toBe(2);
});

it('forgets confirmed secrets and alerts staff when the worker reports a new encryption key', function () {
    $staff = User::factory()->staff()->create();
    nodeWorker()->heartbeat()->assertOk();
    NodeStatus::current()?->update(['secrets' => ['fi_epp_password' => ['fingerprint' => 'abcdef0123456789', 'applied_at' => now()->toIso8601String()]]]);

    nodeWorker()->heartbeat()->assertOk();

    expect(NodeStatus::current()?->secret('fi_epp_password'))->toBeNull()
        ->and(AuditLog::query()->where('event', 'node.config_key_changed')->count())->toBe(1)
        ->and($staff->notifications()->count())->toBe(1);
});
