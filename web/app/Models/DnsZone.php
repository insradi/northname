<?php

namespace App\Models;

use App\Dns\Data\ZoneKey;
use App\Enums\DnssecState;
use App\Enums\DnsZoneStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A zone on Northname DNS (P41). Its records are the rows in `dns_records`; the provider (`provider`) is made to match
 * them by App\Dns\ZonePublisher, and `published_version` catches up with `version` once it has. DNSSEC moves through
 * `dnssec_state` (App\Dns\DnssecProgress); `dnssec` says whether the zone is signed at the provider right now.
 *
 * @property DnsZoneStatus $status
 * @property DnssecState $dnssec_state
 * @property int $version
 * @property int $published_version
 */
#[Fillable([
    'account_id', 'domain_id', 'name', 'provider', 'status', 'version', 'published_version', 'published_at', 'box_addresses',
    'publish_error', 'publish_failures', 'dnssec', 'dnssec_state', 'dnssec_since', 'dnssec_signed_at', 'dnssec_key',
    'ds_operation_id', 'dnssec_problem', 'dnssec_alerted_at',
])]
class DnsZone extends Model
{
    /** The registry didn't take the DS record: the zone stays signed without it. */
    public const PROBLEM_PUBLISH_FAILED = 'publish_failed';

    /** The registry didn't remove the DS record: the zone stays signed while it may still be there. */
    public const PROBLEM_REMOVE_FAILED = 'remove_failed';

    /** The domain no longer uses Northname DNS, so the DS record was not sent. */
    public const PROBLEM_NOT_DELEGATED = 'not_delegated';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DnsZoneStatus::class,
            'version' => 'integer',
            'published_version' => 'integer',
            'published_at' => 'datetime',
            'publish_failures' => 'integer',
            'dnssec' => 'boolean',
            'dnssec_state' => DnssecState::class,
            'dnssec_since' => 'datetime',
            'dnssec_signed_at' => 'datetime',
            'dnssec_key' => 'array',
            'dnssec_alerted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return HasMany<DnsRecord, $this>
     */
    public function records(): HasMany
    {
        return $this->hasMany(DnsRecord::class);
    }

    /**
     * The zone's change history (P64), newest first.
     *
     * @return HasMany<DnsZoneChange, $this>
     */
    public function changes(): HasMany
    {
        return $this->hasMany(DnsZoneChange::class)->latest('id');
    }

    /**
     * Templates applied to the zone (P63), newest first.
     *
     * @return HasMany<DnsTemplateApplication, $this>
     */
    public function templateApplications(): HasMany
    {
        return $this->hasMany(DnsTemplateApplication::class)->latest('id');
    }

    /**
     * The registry operation that last published or removed the zone's DS record.
     *
     * @return BelongsTo<RegistryOperation, $this>
     */
    public function dsOperation(): BelongsTo
    {
        return $this->belongsTo(RegistryOperation::class, 'ds_operation_id');
    }

    /**
     * Whether the provider has every change made so far.
     */
    public function isPublished(): bool
    {
        return $this->published_version >= $this->version;
    }

    public function key(): ?ZoneKey
    {
        return ZoneKey::fromArray($this->getAttribute('dnssec_key'));
    }
}
