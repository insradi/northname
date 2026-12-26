<?php

namespace App\Tools;

/**
 * What people type into the free tools (P70) → the name to ask about, in the DNS's own letters. They paste whole addresses
 * of pages and of mailboxes, so what stands around the name is taken off.
 */
final class NameInput
{
    /** Nobody types more, and nothing longer is a name. */
    public const MOST = 300;

    /**
     * A host name of at least two parts, or null. Parts may start with an underscore, as those of many records do
     * (_dmarc.example.com).
     */
    public static function host(string $typed): ?string
    {
        $text = mb_strtolower(trim($typed));
        // "https://", "mailto:", what stands before an @, and what follows the name in an address.
        $text = (string) preg_replace('~^(?:[a-z][a-z0-9+.-]*://|mailto:)~', '', $text);
        $text = (string) preg_replace('~^[^/?#]*@~', '', $text);
        $text = (string) preg_replace('~[/?#].*$~s', '', $text);
        $text = rtrim((string) preg_replace('~:\d+$~', '', $text), '.');

        if ($text === '' || mb_strlen($text) > self::MOST) {
            return null;
        }

        $labels = array_map(self::label(...), explode('.', $text));

        if (count($labels) < 2 || in_array(null, $labels, true)) {
            return null;
        }

        $name = implode('.', $labels);

        // Four numbers are an address of a computer, not a name.
        return strlen($name) > 253 || preg_match('/^\d+$/', (string) end($labels)) === 1 ? null : $name;
    }

    /**
     * The name under which the DNS keeps what an IP address is called, or null when it is no public address.
     */
    public static function reverse(string $typed): ?string
    {
        $address = trim($typed, " \t\n\r[]");

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        $packed = (string) inet_pton($address);

        return strlen($packed) === 4
            ? implode('.', array_reverse(explode('.', $address))).'.in-addr.arpa'
            : implode('.', array_reverse(str_split(bin2hex($packed)))).'.ip6.arpa';
    }

    private static function label(string $label): ?string
    {
        if (preg_match('/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/D', $label) === 1) {
            return $label;
        }

        $ascii = $label === '' ? false : idn_to_ascii($label, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return is_string($ascii) && preg_match('/^xn--[a-z0-9-]{1,59}$/D', $ascii) === 1 ? $ascii : null;
    }
}
