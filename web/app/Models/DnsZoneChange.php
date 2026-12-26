<?php

namespace App\Models;

use App\Dns\Records\RecordDraft;
use App\Enums\DnsChangeKind;
use App\Forwarding\ForwardDraft;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One change to a zone on Northname DNS (P64): who made it (null for Northname itself), what kind, and the records it
 * removed (`before`) and added (`after`), with where names sent their visitors before and after it (P61). That is all
 * an undo needs. An undo is a change of its own that points at the one it undoes.
 *
 * @property DnsChangeKind $kind
 * @property array<string, string>|null $details
 * @property list<array<string, mixed>> $before
 * @property list<array<string, mixed>> $after
 * @property list<array<string, mixed>>|null $forwards_before
 * @property list<array<string, mixed>>|null $forwards_after
 * @property bool $before_move Made while the domain was in another account (P66)
 */
#[Fillable(['dns_zone_id', 'user_id', 'kind', 'details', 'before', 'after', 'forwards_before', 'forwards_after', 'undoes_change_id', 'undone_by_change_id'])]
class DnsZoneChange extends Model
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
            'kind' => DnsChangeKind::class,
            'details' => 'array',
            'before' => 'array',
            'after' => 'array',
            'forwards_before' => 'array',
            'forwards_after' => 'array',
            'before_move' => 'boolean',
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
     * The change this one undid, if it is an undo.
     *
     * @return BelongsTo<self, $this>
     */
    public function undoes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'undoes_change_id');
    }

    /**
     * The change that undid this one, once undone.
     *
     * @return BelongsTo<self, $this>
     */
    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'undone_by_change_id');
    }

    /**
     * The template application this change made, for templates (P63).
     *
     * @return HasOne<DnsTemplateApplication, $this>
     */
    public function application(): HasOne
    {
        return $this->hasOne(DnsTemplateApplication::class, 'dns_zone_change_id');
    }

    /**
     * @return list<RecordDraft>
     */
    public function beforeRecords(): array
    {
        return self::drafts($this->before);
    }

    /**
     * @return list<RecordDraft>
     */
    public function afterRecords(): array
    {
        return self::drafts($this->after);
    }

    /**
     * The web forwarding this change ended (P61).
     *
     * @return list<ForwardDraft>
     */
    public function beforeForwards(): array
    {
        return self::forwards($this->forwards_before);
    }

    /**
     * @return list<ForwardDraft>
     */
    public function afterForwards(): array
    {
        return self::forwards($this->forwards_after);
    }

    /**
     * Whether it left anything an undo could turn back.
     */
    public function changedAnything(): bool
    {
        return array_any([$this->beforeRecords(), $this->afterRecords(), $this->beforeForwards(), $this->afterForwards()], fn (array $part): bool => $part !== []);
    }

    public function isUndone(): bool
    {
        return $this->getAttribute('undone_by_change_id') !== null;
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

    /**
     * @param  mixed  $forwards  As stored
     * @return list<ForwardDraft>
     */
    private static function forwards(mixed $forwards): array
    {
        $drafts = [];

        foreach (is_array($forwards) ? $forwards : [] as $forward) {
            $draft = ForwardDraft::fromArray($forward);

            if ($draft !== null) {
                $drafts[] = $draft;
            }
        }

        return $drafts;
    }
}
