<?php

namespace App\Models;

use App\Enums\DnsRecordType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One record in a zone on Northname DNS (P41). `name` is relative to the zone ("@" for the zone itself, "www",
 * "_dmarc"), ASCII and lower case; `content` is exactly what the nameservers publish (App\Dns\Records\RecordInput
 * writes it). Records of one name and type share a TTL, as DNS publishes them together.
 *
 * @property DnsRecordType $type
 * @property int $ttl
 */
#[Fillable(['dns_zone_id', 'name', 'type', 'ttl', 'content'])]
class DnsRecord extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DnsRecordType::class,
            'ttl' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<DnsZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(DnsZone::class, 'dns_zone_id');
    }
}
