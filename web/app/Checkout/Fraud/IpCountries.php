<?php

namespace App\Checkout\Fraud;

use Illuminate\Support\Facades\DB;

/**
 * Which country an address belongs to, answered from a table on this server (P47).
 *
 * **Nothing is asked of anybody else.** A customer's address is not sent to a lookup service: the ranges are
 * imported from a freely licensed database (`geoip:import`, DB-IP's IP-to-Country Lite) and kept here. An address
 * that isn't in the table simply has no country, and the signal that needed it is skipped rather than guessed.
 *
 * Addresses are stored as 16 bytes with IPv4 mapped into IPv6, so one comparison serves both families.
 */
class IpCountries
{
    /** @var array<string, string|null> */
    private array $cache = [];

    public function forIp(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        if (array_key_exists($ip, $this->cache)) {
            return $this->cache[$ip];
        }

        $packed = self::pack($ip);

        if ($packed === null) {
            return $this->cache[$ip] = null;
        }

        // The newest range starting at or before the address, which is the only one that can contain it.
        $country = DB::table('ip_country_ranges')
            ->where('start_ip', '<=', $packed)
            ->where('end_ip', '>=', $packed)
            ->orderByDesc('start_ip')
            ->value('country_code');

        $country = is_string($country) ? strtoupper($country) : '';

        // `ZZ` is what the database says for private and reserved ranges — an address behind a proxy, or a test on
        // the office network. That is "we don't know", not a country, and must never look like a mismatch.
        return $this->cache[$ip] = $country === '' || $country === 'ZZ' ? null : $country;
    }

    public function hasData(): bool
    {
        return DB::table('ip_country_ranges')->exists();
    }

    /**
     * An address as the 16 bytes the table stores, or null when it isn't an address at all.
     */
    public static function pack(string $ip): ?string
    {
        $binary = @inet_pton(trim($ip));

        if ($binary === false) {
            return null;
        }

        // IPv4 goes in as ::ffff:a.b.c.d, so IPv4 and IPv6 ranges sort and compare the same way.
        return strlen($binary) === 4 ? str_repeat("\x00", 10)."\xff\xff".$binary : $binary;
    }
}
