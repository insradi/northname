<?php

namespace App\Monitoring;

/**
 * The usual timings (P04): about this environment, alerted at the first failing answer, reminded every
 * `northname.monitoring.remind_hours`.
 */
abstract class BaseCheck implements Check
{
    public function applies(): bool
    {
        return true;
    }

    public function serverWide(): bool
    {
        return false;
    }

    public function confirmMinutes(): int
    {
        return 0;
    }

    public function remindHours(): int
    {
        return config()->integer('northname.monitoring.remind_hours');
    }
}
