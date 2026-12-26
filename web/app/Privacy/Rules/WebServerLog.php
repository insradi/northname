<?php

namespace App\Privacy\Rules;

use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * The web server's own log (P70). It has the pages only: nginx leaves out what follows the "?" in an address, which can be a
 * name somebody looks up or a signed link (infra/scripts/04-app-stack.sh). Debian's logrotate removes it on the server, day by
 * day, not this rule.
 */
final class WebServerLog implements RetentionRule
{
    public function key(): string
    {
        return 'web_server_log';
    }

    public function data(): string
    {
        return __('The website’s log: which pages were asked for, when, and from which internet address and browser');
    }

    public function period(): string
    {
        return Period::days(config()->integer('northname.retention.web_log_days'));
    }

    public function reason(): string
    {
        return __('To find faults and fend off attacks.');
    }

    public function apply(CarbonImmutable $now): int
    {
        return 0;
    }
}
