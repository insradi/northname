<?php

namespace App\Models;

use App\Enums\TransferAwayStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request, seen at the registry, to move a domain to another registrar (P49). Found by the transfer-away poll;
 * owners and technical members are alerted once, with a link to deny it while it is pending.
 *
 * @property TransferAwayStatus $status
 */
#[Fillable([
    'domain_id', 'account_id', 'reference', 'registry_status', 'status', 'detected_at', 'deny_requested_at',
    'deny_requested_by', 'denied_at', 'closed_at',
])]
class TransferAwayRequest extends Model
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
            'status' => TransferAwayStatus::class,
            'detected_at' => 'datetime',
            'deny_requested_at' => 'datetime',
            'denied_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function deniedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deny_requested_by');
    }
}
