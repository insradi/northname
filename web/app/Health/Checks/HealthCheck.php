<?php

namespace App\Health\Checks;

use App\Health\Finding;
use App\Health\HealthContext;

/**
 * One aspect of a domain's health (P64). Each check reports at least one finding when it applies (an "ok" one when
 * nothing is wrong), and none when it doesn't, such as the certificate of a domain without a website.
 */
interface HealthCheck
{
    /**
     * @return list<Finding>
     */
    public function run(HealthContext $context): array;
}
