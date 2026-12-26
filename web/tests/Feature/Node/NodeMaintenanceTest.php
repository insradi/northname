<?php

use App\Enums\NodeJobKind;
use App\Enums\NodeJobStatus;
use App\Models\AuditLog;
use App\Models\NodeJob;
use App\Models\NodeStatus;
use App\Models\User;
use App\Registry\Fake\FakeBackend;
use Illuminate\Support\Facades\DB;
use Tests\Support\SimulatedNodeWorker;

it('alerts staff once when the worker stops sending heartbeats, and again when it is back', function () {
    $staff = User::factory()->staff()->withAppAuthentication()->create();
    $worker = new SimulatedNodeWorker($this, new FakeBackend);
    $worker->heartbeat()->assertOk();

    $this->artisan('node:maintenance')->assertSuccessful();
    expect($staff->notifications()->count())->toBe(0);

    $this->travel(6)->minutes();
    $this->artisan('node:maintenance')->assertSuccessful();
    $this->artisan('node:maintenance')->assertSuccessful();

    expect($staff->notifications()->count())->toBe(1)
        ->and((string) json_encode($staff->notifications()->first()?->data))->toContain('offline')
        ->and(AuditLog::query()->where('event', 'node.offline')->count())->toBe(1);

    $worker->heartbeat()->assertOk();

    expect($staff->notifications()->count())->toBe(2)
        ->and(NodeStatus::current()?->getAttribute('offline_alerted_at'))->toBeNull()
        ->and(AuditLog::query()->where('event', 'node.back_online')->count())->toBe(1);
});

it('does not alert about a worker that has never reported', function () {
    $staff = User::factory()->staff()->create();

    $this->artisan('node:maintenance')->assertSuccessful();

    expect($staff->notifications()->count())->toBe(0);
});

it('removes payloads of finished jobs after an hour and expires jobs nobody picked up', function () {
    $finished = NodeJob::create([
        'kind' => NodeJobKind::Epp,
        'command' => 'domain.info',
        'status' => NodeJobStatus::Completed,
        'payload' => ['domain' => 'vanha.fi'],
        'result' => ['domain' => 'vanha.fi'],
    ]);
    $unclaimed = NodeJob::create([
        'kind' => NodeJobKind::Epp,
        'command' => 'domain.info',
        'status' => NodeJobStatus::Pending,
        'payload' => ['domain' => 'odottaa.fi'],
        'deadline_at' => now()->addMinute(),
    ]);

    $this->travel(2)->hours();
    $this->artisan('node:maintenance')->assertSuccessful();

    expect(DB::table('node_jobs')->where('id', $finished->id)->value('payload'))->toBeNull()
        ->and(DB::table('node_jobs')->where('id', $finished->id)->value('result'))->toBeNull()
        ->and($unclaimed->fresh()?->status)->toBe(NodeJobStatus::Expired);
});
