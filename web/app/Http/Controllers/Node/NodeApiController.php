<?php

namespace App\Http\Controllers\Node;

use App\Node\NodeJobBroker;
use App\Registry\Node\PollMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NodeApiController
{
    public function __construct(private readonly NodeJobBroker $broker) {}

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'worker_version' => ['required', 'string', 'max:50'],
            'environment' => ['nullable', 'string', 'in:test,production'],
            'epp' => ['required', 'array'],
            'epp.connected' => ['required', 'boolean'],
            'epp.error' => ['nullable', 'string', 'max:255'],
            'config_public_key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/'],
        ]);

        return new JsonResponse($this->broker->heartbeat($data));
    }

    public function lease(Request $request): JsonResponse
    {
        $data = $request->validate([
            'max' => ['required', 'integer', 'between:1,10'],
            'wait_seconds' => ['required', 'integer', 'between:0,'.config()->integer('northname.node_api.max_long_poll_seconds')],
        ]);

        return new JsonResponse(['jobs' => $this->broker->lease((int) $data['max'], (int) $data['wait_seconds'])]);
    }

    public function pollMessage(Request $request, PollMessages $messages): JsonResponse
    {
        /** @var array{message_id: string, text: string, queued_at?: string|null, object?: string|null, remaining?: int|null} $data */
        $data = $request->validate([
            'message_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{1,100}$/'],
            'queued_at' => ['nullable', 'date'],
            'text' => ['required', 'string', 'max:500'],
            'object' => ['nullable', 'string', 'max:253'],
            'remaining' => ['nullable', 'integer', 'min:0'],
        ]);

        return new JsonResponse(['status' => $messages->receive($data)]);
    }

    public function result(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'lease_token' => ['required', 'string', 'size:64'],
            'status' => ['required', 'string', 'in:succeeded,failed'],
            'result' => ['nullable', 'array'],
            'error' => ['required_if:status,failed', 'array'],
            'error.kind' => ['required_if:status,failed', 'string', 'in:retryable,permanent,needs_human'],
            'error.code' => ['required_if:status,failed', 'string', 'max:50'],
            'error.message' => ['required_if:status,failed', 'string', 'max:1000'],
            'error.retry_after' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        return match ($this->broker->complete($uuid, $data)) {
            'accepted' => new JsonResponse(['status' => 'accepted']),
            'duplicate' => new JsonResponse(['status' => 'duplicate']),
            'not_found' => new JsonResponse(['error' => 'not_found'], 404),
            'lease_lost' => new JsonResponse(['error' => 'lease_lost'], 409),
        };
    }
}
