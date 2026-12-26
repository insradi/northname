<?php

namespace App\Models;

use App\Dns\Records\RecordDraft;
use App\Dns\Templates\Template;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A template applied to a zone (P63): the records it added and the ones it removed, which is all undoing it needs.
 * `variables` are the values the records were made from; like the records, they are public once published.
 *
 * @property array<string, string> $variables
 * @property list<array<string, mixed>> $added
 * @property list<array<string, mixed>> $removed
 * @property Carbon|null $undone_at
 */
#[Fillable([
    'dns_zone_id', 'dns_zone_change_id', 'user_id', 'source', 'provider_id', 'service_id', 'service_name', 'host',
    'variables', 'added', 'removed', 'undone_at', 'undone_by',
])]
class DnsTemplateApplication extends Model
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
            'variables' => 'array',
            'added' => 'array',
            'removed' => 'array',
            'undone_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DnsZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(DnsZone::class, 'dns_zone_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The zone history entry this application made (P64), through which it is undone.
     *
     * @return BelongsTo<DnsZoneChange, $this>
     */
    public function change(): BelongsTo
    {
        return $this->belongsTo(DnsZoneChange::class, 'dns_zone_change_id');
    }

    /**
     * @return list<RecordDraft>
     */
    public function addedRecords(): array
    {
        return self::drafts($this->added);
    }

    /**
     * @return list<RecordDraft>
     */
    public function removedRecords(): array
    {
        return self::drafts($this->removed);
    }

    /**
     * Where the template came from: `builtin/<serviceId>` or `<providerId>/<serviceId>`, as Template::key() says.
     */
    public function templateKey(): string
    {
        return $this->getAttribute('source') === Template::BUILT_IN
            ? 'builtin/'.$this->getAttribute('service_id')
            : $this->getAttribute('provider_id').'/'.$this->getAttribute('service_id');
    }

    /**
     * @param  mixed  $records  As stored
     * @return list<RecordDraft>
     */
    private static function drafts(mixed $records): array
    {
        $drafts = [];

        foreach (is_array($records) ? $records : [] as $record) {
            $draft = RecordDraft::fromArray($record);

            if ($draft !== null) {
                $drafts[] = $draft;
            }
        }

        return $drafts;
    }
}
