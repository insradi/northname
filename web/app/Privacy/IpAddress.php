<?php

namespace App\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Shortens an IP address so it names a network, not a person (P57): the first three parts of an IPv4 address, the
 * first 48 bits of an IPv6 one, written with the prefix length so a shortened address is never mistaken for a whole
 * one, and never shortened twice.
 */
final class IpAddress
{
    public static function shorten(string $ip): ?string
    {
        if (self::isShortened($ip)) {
            return $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return implode('.', array_slice(explode('.', $ip), 0, 3)).'.0/24';
        }

        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;

        if ($packed === false) {
            return null;
        }

        $network = inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10));

        return $network === false ? null : $network.'/48';
    }

    /**
     * What one subscriber has, for counting what somebody does: an IPv4 address, or the 64 bits of an IPv6 one that a home or a
     * server gets as a whole and can change the rest of at will.
     */
    public static function subscriber(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 8));
    }

    public static function isShortened(string $ip): bool
    {
        return str_contains($ip, '/');
    }

    /**
     * Shortens the addresses in $column of the rows whose $dateColumn is before $before, and empties the $clear
     * columns with them. By query, so models that refuse changes (the audit log) are left to this alone. Returns how
     * many rows changed.
     *
     * @param  list<string>  $clear
     */
    public static function shortenOlder(string $table, string $column, string $dateColumn, CarbonImmutable $before, array $clear = []): int
    {
        $changed = 0;

        DB::table($table)
            ->select(['id', $column])
            ->where($dateColumn, '<', $before)
            ->whereNotNull($column)
            ->where($column, 'not like', '%/%')
            ->chunkById(500, function ($rows) use ($table, $column, $clear, &$changed): void {
                foreach ($rows as $row) {
                    DB::table($table)->where('id', $row->id)->update([$column => self::shorten((string) $row->{$column}), ...array_fill_keys($clear, null)]);
                    $changed++;
                }
            });

        return $changed;
    }
}
