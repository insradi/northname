<?php

namespace App\Models;

use App\Enums\OwnRenewalCategory;
use App\Enums\OwnRenewalSource;
use App\Observers\OwnRenewalObserver;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

/**
 * Something Northname itself must renew or pay (P55): a domain, a certificate, a registrar fee, a server. Detected
 * rows (`detector_key`) are kept up to date by App\OwnRenewals\OwnRenewals; staff rows are entered in the admin.
 *
 * @property OwnRenewalSource $source
 * @property OwnRenewalCategory $category
 * @property ?CarbonImmutable $due_on
 * @property bool $renews_itself
 * @property ?string $repeats
 * @property ?int $amount_cents
 * @property ?string $problem
 */
#[Fillable([
    'source', 'detector_key', 'category', 'title', 'due_on', 'renews_itself', 'repeats', 'amount_cents', 'currency',
    'detail', 'problem', 'notes', 'checked_at',
])]
#[ObservedBy(OwnRenewalObserver::class)]
class OwnRenewal extends Model
{
    /** What staff add in the admin; the detection sets its own. */
    protected $attributes = [
        'source' => 'staff',
        'currency' => 'EUR',
        'renews_itself' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => OwnRenewalSource::class,
            'category' => OwnRenewalCategory::class,
            'due_on' => 'immutable_date',
            'renews_itself' => 'boolean',
            'amount_cents' => 'integer',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * Whole days until the due date (negative once it has passed), or null when the date isn't known.
     */
    public function daysLeft(?CarbonInterface $today = null): ?int
    {
        if ($this->due_on === null) {
            return null;
        }

        $today = CarbonImmutable::parse(($today ?? CarbonImmutable::now('UTC'))->toDateString(), 'UTC');

        return (int) $today->diffInDays(CarbonImmutable::parse($this->due_on->toDateString(), 'UTC'), false);
    }

    /**
     * The next due date of something that repeats; null for a one-off.
     */
    public function nextDueOn(): ?CarbonImmutable
    {
        return match ($this->repeats) {
            'monthly' => $this->due_on?->addMonthNoOverflow(),
            'yearly' => $this->due_on?->addYearNoOverflow(),
            default => null,
        };
    }
}
