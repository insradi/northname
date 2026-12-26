<?php

namespace App\Models;

use App\Enums\AbuseCategory;
use App\Enums\AbuseOutcome;
use App\Enums\AbuseReportStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A report that a domain is used for abuse (P48), from the public form, by email (P62) or entered by staff. Handled in the admin
 * (App\Abuse\AbuseReports); child sexual abuse material only in the restricted queue.
 *
 * @property AbuseCategory $category
 * @property AbuseReportStatus $status
 * @property ?AbuseOutcome $outcome
 * @property CarbonImmutable $respond_by
 * @property bool $reporter_is_authority
 * @property ?string $reporter_email
 * @property string $domain_name
 * @property string $locale
 * @property string $uuid
 */
#[Fillable([
    'source', 'category', 'status', 'domain_name', 'domain_id', 'evidence', 'reporter_name', 'reporter_email',
    'reporter_organisation', 'reporter_is_authority', 'locale', 'ip', 'respond_by', 'acknowledged_at', 'taken_at',
    'taken_by', 'holder_notified_at', 'hotline_reference', 'outcome', 'closing_note', 'closed_at', 'closed_by',
    'reminded_at',
])]
class AbuseReport extends Model
{
    public const SOURCE_WEB = 'web';

    public const SOURCE_STAFF = 'staff';

    public const SOURCE_EMAIL = 'email';

    protected static function booted(): void
    {
        static::creating(function (AbuseReport $report): void {
            $report->uuid = (string) Str::uuid();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => AbuseCategory::class,
            'status' => AbuseReportStatus::class,
            'outcome' => AbuseOutcome::class,
            'reporter_is_authority' => 'boolean',
            'respond_by' => 'immutable_datetime',
            'acknowledged_at' => 'datetime',
            'taken_at' => 'datetime',
            'holder_notified_at' => 'datetime',
            'closed_at' => 'datetime',
            'reminded_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * What the reporter and staff call it: "AR-000042".
     */
    public function reference(): string
    {
        return 'AR-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }

    public function isRestricted(): bool
    {
        return $this->category->isRestricted();
    }

    /**
     * Nobody has taken it and its review deadline has passed.
     */
    public function isOverdue(?CarbonInterface $now = null): bool
    {
        return $this->status === AbuseReportStatus::New && $this->respond_by->lessThanOrEqualTo($now ?? now());
    }
}
