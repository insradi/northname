<?php

namespace App\Tools;

use App\Health\HealthContext;
use App\Health\HealthReport;

/**
 * What the DNSSEC check or the check of the email records found out about a domain (P70): the findings, and what they were made
 * from.
 */
final readonly class CheckResult
{
    /**
     * @param  string  $domain  The domain checked: the one a longer name belongs to
     * @param  HealthReport|null  $report  Null when there is no such domain
     */
    public function __construct(
        public string $domain,
        public ?HealthReport $report = null,
        public ?HealthContext $context = null,
    ) {}
}
