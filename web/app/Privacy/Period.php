<?php

namespace App\Privacy;

/**
 * A retention period in words, in the reader's language ("30 days", "1 year").
 */
final class Period
{
    public static function minutes(int $minutes): string
    {
        return $minutes % 60 === 0
            ? trans_choice(':count hour|:count hours', intdiv($minutes, 60))
            : trans_choice(':count minute|:count minutes', $minutes);
    }

    public static function days(int $days): string
    {
        return trans_choice(':count day|:count days', $days);
    }

    public static function months(int $months): string
    {
        return trans_choice(':count month|:count months', $months);
    }

    public static function years(int $years): string
    {
        return trans_choice(':count year|:count years', $years);
    }
}
