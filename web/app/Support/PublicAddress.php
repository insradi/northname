<?php

namespace App\Support;

/**
 * Whether an address is one that anybody on the internet can reach (P51): the one question for every connection this server makes
 * to somewhere a stranger has named, such as a customer's webhook, a domain's website or a nameserver. Everything else (private
 * networks, this host itself, link-local, multicast, and IPv6 addresses that wrap such an IPv4 one) would be a way into our own network.
 */
final class PublicAddress
{
    public static function is(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = (string) inet_pton($address);

        // Multicast and what is kept for later: PHP takes those for public.
        if (strlen($packed) === 4) {
            return ord($packed[0]) < 224;
        }

        // Multicast; IPv4 written as IPv6, and through NAT64 and 6to4.
        $wrapped = match (true) {
            $packed[0] === "\xff" => "\0\0\0\0",
            str_starts_with($packed, str_repeat("\0", 10)."\xff\xff"), str_starts_with($packed, "\x00\x64\xff\x9b") => substr($packed, 12),
            str_starts_with($packed, "\x20\x02") => substr($packed, 2, 4),
            default => null,
        };

        return $wrapped === null || self::is((string) inet_ntop($wrapped));
    }
}
