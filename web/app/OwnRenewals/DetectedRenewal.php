<?php

namespace App\OwnRenewals;

use App\Enums\OwnRenewalCategory;
use Carbon\CarbonImmutable;

/**
 * One thing `own-renewals:check` found (P55). A problem means it couldn't be read this time; the date last read then
 * stays, because a check never guesses.
 */
final readonly class DetectedRenewal
{
    public function __construct(
        public string $key,
        public OwnRenewalCategory $category,
        public string $title,
        public ?CarbonImmutable $dueOn = null,
        public bool $renewsItself = false,
        public ?string $detail = null,
        public ?string $problem = null,
    ) {}
}
