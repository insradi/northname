<?php

namespace App\Privacy;

use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies every retention rule (P57), nightly through `retention:apply`, and logs how many records each changed (the
 * counts only: `retention.applied`). A dry run applies them inside a transaction it then rolls back, to show what
 * would change.
 */
class Retention
{
    /**
     * @return array<string, int> Rule key => records deleted or anonymised
     */
    public function apply(bool $dryRun = false, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $counts = [];

        if ($dryRun) {
            DB::beginTransaction();
        }

        try {
            foreach (RetentionRules::all() as $rule) {
                $counts[$rule->key()] = $rule->apply($now);
            }
        } finally {
            if ($dryRun) {
                DB::rollBack();
            }
        }

        if (! $dryRun) {
            Audit::record('retention.applied', null, array_filter($counts));
        }

        return $counts;
    }
}
