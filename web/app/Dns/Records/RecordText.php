<?php

namespace App\Dns\Records;

use App\Enums\DnsRecordType;

/**
 * Records between the two forms they have (P41): what the nameservers publish (`dns_records.content`, host names
 * ending in a dot, TXT in quoted strings of at most 255 bytes) and what a customer reads and types.
 */
final class RecordText
{
    /**
     * The value a customer sees and edits. RecordInput takes it back unchanged.
     */
    public static function value(DnsRecordType $type, string $content): string
    {
        return match ($type) {
            DnsRecordType::TXT => self::decodeTxt($content),
            DnsRecordType::CNAME, DnsRecordType::NS => self::host($content),
            DnsRecordType::MX => self::hostAtEnd($content, 2),
            DnsRecordType::SRV => self::hostAtEnd($content, 4),
            default => $content,
        };
    }

    /**
     * A TTL as people say it: "5 minutes", "1 hour", "1 day".
     */
    public static function ttl(int $seconds): string
    {
        return match (true) {
            $seconds > 0 && $seconds % 86400 === 0 => trans_choice(':count day|:count days', intdiv($seconds, 86400), ['count' => intdiv($seconds, 86400)]),
            $seconds > 0 && $seconds % 3600 === 0 => trans_choice(':count hour|:count hours', intdiv($seconds, 3600), ['count' => intdiv($seconds, 3600)]),
            $seconds > 0 && $seconds % 60 === 0 => trans_choice(':count minute|:count minutes', intdiv($seconds, 60), ['count' => intdiv($seconds, 60)]),
            default => trans_choice(':count second|:count seconds', $seconds, ['count' => $seconds]),
        };
    }

    /**
     * A record's full name: the zone for "@", otherwise the name followed by the zone.
     */
    public static function fullName(string $name, string $zone): string
    {
        return $name === '@' ? $zone : $name.'.'.$zone;
    }

    /**
     * Text as DNS publishes it in a TXT record: quoted strings of at most 255 bytes each, with quotes, backslashes and
     * anything outside printable ASCII escaped (RFC 1035 section 5.1).
     */
    public static function encodeTxt(string $text): string
    {
        if ($text === '') {
            return '""';
        }

        $strings = [];

        foreach (str_split($text, 255) as $chunk) {
            $escaped = '';

            foreach (str_split($chunk) as $byte) {
                $code = ord($byte);
                $escaped .= match (true) {
                    $byte === '"', $byte === '\\' => '\\'.$byte,
                    $code < 32 || $code > 126 => sprintf('\\%03d', $code),
                    default => $byte,
                };
            }

            $strings[] = '"'.$escaped.'"';
        }

        return implode(' ', $strings);
    }

    /**
     * The text of a TXT record: its quoted strings joined, escapes undone. Text that isn't quoted comes back as it is.
     */
    public static function decodeTxt(string $content): string
    {
        $strings = self::quotedStrings(trim($content));

        return $strings === null ? $content : implode('', $strings);
    }

    /**
     * The strings of text written as one or more quoted strings ("a" "b"), or null when it isn't written that way.
     *
     * @return list<string>|null
     */
    public static function quotedStrings(string $text): ?array
    {
        if (preg_match('/^"(?:[^"\\\\]|\\\\.)*"(?:\s+"(?:[^"\\\\]|\\\\.)*")*$/s', $text) !== 1) {
            return null;
        }

        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/s', $text, $matches);

        return array_map(self::unescape(...), $matches[1]);
    }

    private static function unescape(string $escaped): string
    {
        return (string) preg_replace_callback(
            '/\\\\(\d{3}|.)/s',
            fn (array $match): string => ctype_digit($match[1]) && strlen($match[1]) === 3 ? chr((int) $match[1] % 256) : $match[1],
            $escaped,
        );
    }

    /**
     * A host name without its final dot ("." itself, the root, stays).
     */
    private static function host(string $name): string
    {
        return $name === '.' ? '.' : rtrim($name, '.');
    }

    /**
     * Content whose last field is a host name (MX, SRV): the fields before it as they are.
     */
    private static function hostAtEnd(string $content, int $fields): string
    {
        $parts = preg_split('/\s+/', trim($content)) ?: [];

        if (count($parts) !== $fields) {
            return $content;
        }

        $parts[$fields - 1] = self::host($parts[$fields - 1]);

        return implode(' ', $parts);
    }
}
