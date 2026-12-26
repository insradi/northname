<?php

namespace App\Monitoring\Checks;

use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\PackageAdvisories;

/**
 * No security problem is known in the packages the app runs on (P56), as `packages:check` found it out last night.
 */
class Packages extends BaseCheck
{
    private const DAYS = 3;

    private const NAMED = 5;

    public function key(): string
    {
        return 'packages';
    }

    public function label(): string
    {
        return 'Security of the packages';
    }

    public function remindHours(): int
    {
        return 24;
    }

    public function run(): CheckResult
    {
        $last = PackageAdvisories::last();

        if ($last === null) {
            return CheckResult::unknown('Not looked up yet: packages:check runs every night.');
        }

        $problems = array_map(fn (array $one): string => $one['package'].' ('.implode(', ', array_filter([$one['id'], $one['title']])).')', $last['found']);

        if ($problems !== []) {
            $more = count($problems) - self::NAMED;

            return CheckResult::failing('A security problem has been published in: '.implode('; ', array_slice($problems, 0, self::NAMED)).($more > 0 ? "; and {$more} more" : '').'. Update the packages and push, or accept it with the reason in composer.json (config.audit.ignore).');
        }

        return $last['at']->lt(now()->subDays(self::DAYS))
            ? CheckResult::unknown("Packagist hasn’t been asked since {$last['at']->format('Y-m-d')}.")
            : CheckResult::ok("Nothing known, as of {$last['at']->format('Y-m-d H:i')} UTC.");
    }
}
