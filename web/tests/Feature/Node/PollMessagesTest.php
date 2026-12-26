<?php

use App\Enums\DriftField;
use App\Enums\RegistryBackend;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\RegistryOperation;
use App\Models\RegistryPollMessage;
use App\Models\Tld;
use App\Models\User;
use App\Registry\BackendManager;

beforeEach(function () {
    // Checks started by messages run against the fake registry instead of node.
    app(BackendManager::class)->fake();
});

it('stores a poll message the worker forwards, once', function () {
    $worker = simulatedNode();
    $message = [
        'message_id' => '55d226ee-ab8a-44d6-99ad-b1f400d5f4fd',
        'queued_at' => '2026-09-16T09:01:00+00:00',
        'text' => 'Contact created',
        'object' => 'C5137125',
        'remaining' => 32,
    ];

    $worker->post('/internal/node/v1/poll-messages', $message)->assertOk()->assertJson(['status' => 'accepted']);
    $worker->post('/internal/node/v1/poll-messages', $message)->assertOk()->assertJson(['status' => 'duplicate']);

    $stored = RegistryPollMessage::query()->sole();

    expect($stored->backend)->toBe(RegistryBackend::FiEpp)
        ->and($stored->type)->toBe('contact_created')
        ->and($stored->domain_name)->toBeNull()
        ->and($stored->processed_at)->not->toBeNull()
        ->and($stored->payload)->toMatchArray(['text' => 'Contact created', 'object' => 'C5137125', 'remaining' => 32]);
});

it('only keeps messages that echo what Northname did itself', function () {
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->for(Tld::factory()->fi())->create(['name' => 'oma.fi', 'unicode_name' => 'oma.fi']);

    simulatedNode()->post('/internal/node/v1/poll-messages', ['message_id' => 'm-1', 'text' => 'Domain created', 'object' => 'oma.fi'])->assertOk();

    expect(RegistryOperation::query()->count())->toBe(0)
        ->and($staff->notifications()->count())->toBe(0)
        ->and(RegistryPollMessage::query()->sole()->domain_name)->toBe($domain->name);
});

it('tells staff about anything else and checks the domain it names against the registry', function () {
    $staff = User::factory()->staff()->create();
    // The registry no longer has it: the message says it moved away.
    $domain = Domain::factory()->for(Tld::factory()->fi())->create(['name' => 'lahtenyt.fi', 'unicode_name' => 'lahtenyt.fi']);

    simulatedNode()->post('/internal/node/v1/poll-messages', ['message_id' => 'm-2', 'text' => 'Domain transferred', 'object' => 'LAHTENYT.fi'])->assertOk();

    $check = RegistryCheck::query()->sole();
    $drift = RegistryDrift::query()->sole();

    // Nothing is changed unseen: the difference waits for staff (P43).
    expect(RegistryOperation::query()->count())->toBe(0)
        ->and($check->source)->toBe(RegistryCheck::POLL)
        ->and($check->backend)->toBe(RegistryBackend::FiEpp)
        ->and($drift->field)->toBe(DriftField::Missing)
        ->and($drift->domain_id)->toBe($domain->id)
        ->and($domain->fresh()->status)->toBe($domain->status)
        ->and($staff->notifications()->count())->toBe(2)
        ->and(AuditLog::query()->where('event', 'registry.poll_message')->count())->toBe(1);
});

it('refuses a poll message that is not signed by the worker', function () {
    simulatedNode()->post('/internal/node/v1/poll-messages', ['message_id' => 'm-3', 'text' => 'Domain deleted'], secret: str_repeat('1', 64))
        ->assertUnauthorized();

    expect(RegistryPollMessage::query()->count())->toBe(0);
});

it('rejects a malformed poll message', function () {
    simulatedNode()->post('/internal/node/v1/poll-messages', ['message_id' => 'no spaces allowed', 'text' => 'x'])
        ->assertUnprocessable();
});
