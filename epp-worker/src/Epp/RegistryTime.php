<?php

namespace Northname\EppWorker\Epp;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Traficom's dates. Most come without a time zone ("2027-09-16T19:51:31.78"), and they are Finnish time: the same
 * server stamps contact records "+03:00" in summer. "0001-01-01T00:00:00" means "never".
 */
final class RegistryTime
{
    public static function parse(string $value): ?DateTimeImmutable
    {
        $value = trim($value);

        if ($value === '' || str_starts_with($value, '0001-01-01')) {
            return null;
        }

        $hasZone = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value) === 1;

        try {
            return new DateTimeImmutable($value, $hasZone ? null : new DateTimeZone('Europe/Helsinki'));
        } catch (Exception) {
            return null;
        }
    }

    /**
     * ISO 8601 in UTC, as the node protocol carries dates.
     */
    public static function wire(string $value): ?string
    {
        return self::parse($value)?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    /**
     * The calendar date in Finnish time, as <domain:curExpDate> wants it.
     */
    public static function finnishDate(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('Europe/Helsinki'))->format('Y-m-d');
    }
}
