<?php

namespace App\Privacy;

use Carbon\CarbonImmutable;

/**
 * One kind of personal data and how long it is kept (P57). The privacy policy shows what it is, how long and why, in
 * the reader's language; `retention:apply` calls apply() every night. Both come from the same rule, so the policy can't
 * promise what the app doesn't do.
 */
interface RetentionRule
{
    /** A stable name, for the log and the tests. */
    public function key(): string;

    /** What the data is. */
    public function data(): string;

    /** How long it is kept. */
    public function period(): string;

    /** Why that long. */
    public function reason(): string;

    /**
     * Deletes or anonymises what is past its time, as of $now. Returns how many records it changed.
     */
    public function apply(CarbonImmutable $now): int;
}
