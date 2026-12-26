<?php

namespace App\Dns\Records;

/**
 * SPF records (RFC 7208) as templates change them (P63). A name can have only one SPF record, so a template's senders
 * (Domain Connect's SPFM record) are added to the record already there instead of replacing it.
 */
final class SpfRecord
{
    /**
     * The SPF text with $rules added. Mechanisms already there stay first, in their order; new ones follow, each only
     * once; then `all` and the modifiers. A new record ends in `~all`. An existing `-all` becomes `~all`, because
     * Domain Connect has the least restrictive policy win: the service's own record would say `~all`. Any other
     * `all`, or none (a record that ends in `redirect=`), is kept.
     */
    public static function merge(?string $current, string $rules): string
    {
        $mechanisms = [];
        $modifiers = [];
        $all = null;

        foreach (self::terms($current ?? '') as $term) {
            if (preg_match('/^([+?~-]?)all$/i', $term, $match) === 1) {
                $all = $match[1];
            } elseif (self::isModifier($term)) {
                $modifiers[] = $term;
            } else {
                $mechanisms[] = $term;
            }
        }

        $known = array_map(strtolower(...), $mechanisms);

        foreach (self::terms($rules) as $term) {
            if (preg_match('/^[+?~-]?all$/i', $term) === 1 || self::isModifier($term) || in_array(strtolower($term), $known, true)) {
                continue;
            }

            $mechanisms[] = $term;
            $known[] = strtolower($term);
        }

        if ($current === null || $all === '-') {
            $all = '~';
        }

        return implode(' ', array_merge(['v=spf1'], $mechanisms, $all === null ? [] : [$all.'all'], $modifiers));
    }

    /**
     * Whether $term is an SPF mechanism a customer may add: include, a, mx, ptr, ip4, ip6 or exists, with an optional
     * qualifier. `all` is left to the record itself.
     */
    public static function isMechanism(string $term): bool
    {
        $domain = '[a-z0-9_%{}.-]+';

        return preg_match(
            '#^[+?~-]?(include:'.$domain.'|exists:'.$domain.'|(a|mx)(:'.$domain.')?(/\d{1,2})?(//\d{1,3})?|ptr(:'.$domain.')?'
            .'|ip4:\d{1,3}(\.\d{1,3}){3}(/\d{1,2})?|ip6:[0-9a-f:.]+(/\d{1,3})?)$#i',
            $term,
        ) === 1;
    }

    /**
     * The terms of an SPF record, without its version.
     *
     * @return list<string>
     */
    private static function terms(string $text): array
    {
        return array_values(array_filter(
            preg_split('/\s+/', trim($text)) ?: [],
            fn (string $term): bool => $term !== '' && strtolower($term) !== 'v=spf1',
        ));
    }

    private static function isModifier(string $term): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]*=/i', $term) === 1;
    }
}
