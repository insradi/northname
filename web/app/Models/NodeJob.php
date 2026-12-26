<?php

namespace App\Models;

use App\Enums\NodeJobKind;
use App\Enums\NodeJobStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Work for the EPP worker on node, leased over the internal API (App\Node\NodeJobBroker). Payloads can hold contact
 * data, auth codes or sealed secrets: encrypted at rest and removed as soon as they aren't needed.
 *
 * @property string $uuid
 * @property NodeJobKind $kind
 * @property string $command
 * @property ?string $reference
 * @property int $priority
 * @property NodeJobStatus $status
 * @property ?string $expected_fingerprint
 * @property ?string $error_kind
 * @property ?string $error_code
 * @property ?string $error_message
 * @property int $attempts
 * @property ?string $lease_token
 */
#[Fillable([
    'kind', 'command', 'reference', 'priority', 'status', 'payload', 'result', 'expected_fingerprint', 'error_kind',
    'error_code', 'error_message', 'attempts', 'lease_token', 'leased_until', 'deadline_at', 'completed_at',
])]
#[Hidden(['payload', 'result', 'lease_token'])]
class NodeJob extends Model
{
    use HasUuids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => NodeJobKind::class,
            'status' => NodeJobStatus::class,
            'payload' => 'encrypted:array',
            'result' => 'encrypted:array',
            'priority' => 'integer',
            'attempts' => 'integer',
            'leased_until' => 'datetime',
            'deadline_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
