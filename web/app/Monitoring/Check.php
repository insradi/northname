<?php

namespace App\Monitoring;

/**
 * One monitoring check (P04). It finds out one thing and says so in a sentence for staff; when it can't find out, it
 * answers unknown rather than guess the alarming answer. Most checks extend BaseCheck for the usual timings.
 */
interface Check
{
    /** Stable name, the row in `monitor_checks`. */
    public function key(): string;

    /** What it watches, for staff ("Disk space on server"). */
    public function label(): string;

    /** Whether there is anything to watch here: an installation without .fi has no node (P75). */
    public function applies(): bool;

    /** About the server as a whole, so only the environment that owns the server runs it (App\Support\ServerRole). */
    public function serverWide(): bool;

    /** How long a failure lasts before the first alert: a blip in a network check isn't worth an email. */
    public function confirmMinutes(): int;

    /** How often a failure that lasts is emailed again. */
    public function remindHours(): int;

    public function run(): CheckResult;
}
