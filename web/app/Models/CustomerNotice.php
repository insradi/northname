<?php

namespace App\Models;

use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\CustomerNoticeStatus;
use App\Notices\NoticeText;
use App\Support\Localization\Locales;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A notice to every customer, or to those it concerns (P56): written once by staff, in each of the shop's languages, and sent by
 * App\Notices\NoticeSender. Once it is on its way nothing in it changes any more: some customers have it already.
 *
 * @property int $id
 * @property string $uuid
 * @property CustomerNoticeKind $kind
 * @property CustomerNoticeStatus $status
 * @property array<string, array{subject?: ?string, body?: ?string}> $texts
 * @property ?CarbonImmutable $takes_effect_on
 * @property CustomerNoticeAudience $audience
 * @property ?list<string> $registries
 * @property ?list<string> $domains
 * @property bool $tell_holders
 * @property ?Carbon $shown_until
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?int $written_by
 * @property ?int $sent_by
 */
#[Fillable([
    'kind', 'status', 'texts', 'takes_effect_on', 'audience', 'registries', 'domains', 'tell_holders', 'shown_until', 'written_by', 'sent_by',
    'started_at', 'finished_at',
])]
class CustomerNotice extends Model
{
    use HasUuids;

    /** What customers have been told, and whom we meant to tell. */
    private const SAID = ['kind', 'texts', 'takes_effect_on', 'audience', 'registries', 'domains', 'tell_holders'];

    protected $attributes = [
        'status' => 'draft',
        'tell_holders' => false,
    ];

    protected static function booted(): void
    {
        static::updating(function (CustomerNotice $notice): void {
            if ($notice->getOriginal('status') !== CustomerNoticeStatus::Draft && $notice->isDirty(self::SAID)) {
                throw new LogicException('Customers have this notice already, so it can’t change any more. Write another one.');
            }
        });

        static::deleting(function (CustomerNotice $notice): void {
            if ($notice->status !== CustomerNoticeStatus::Draft) {
                throw new LogicException('Customers have this notice already, so it stays.');
            }
        });
    }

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
            'kind' => CustomerNoticeKind::class,
            'status' => CustomerNoticeStatus::class,
            'texts' => 'array',
            'takes_effect_on' => 'immutable_date',
            'audience' => CustomerNoticeAudience::class,
            'registries' => 'array',
            'domains' => 'array',
            'tell_holders' => 'boolean',
            'shown_until' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * What it says, in the reader's language.
     */
    public function text(?string $locale = null): NoticeText
    {
        return NoticeText::of($this, $locale ?? app()->getLocale());
    }

    /**
     * What staff call it: its English subject.
     */
    public function title(): string
    {
        $subject = trim((string) ($this->texts[Locales::default()]['subject'] ?? ''));

        return $subject === '' ? 'Untitled' : NoticeText::of($this, Locales::default())->subject;
    }

    public function isDraft(): bool
    {
        return $this->status === CustomerNoticeStatus::Draft;
    }

    /**
     * Whether it stands on every page of the site now.
     */
    public function isOnSite(): bool
    {
        return ! $this->isDraft() && $this->shown_until?->isFuture() === true;
    }

    /**
     * Whether accounts that come only now have to hear of it as well.
     */
    public function isOpenToLaterAccounts(): bool
    {
        return $this->kind->reachesLaterAccounts() && $this->audience->isOpen() && $this->takes_effect_on?->isFuture() === true;
    }

    /**
     * Whether emails still leave, now or for accounts to come.
     */
    public function canBeStopped(): bool
    {
        return $this->status === CustomerNoticeStatus::Sending || ($this->status === CustomerNoticeStatus::Sent && $this->isOpenToLaterAccounts());
    }

    /**
     * @return HasMany<CustomerNoticeDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(CustomerNoticeDelivery::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function writer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'written_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
