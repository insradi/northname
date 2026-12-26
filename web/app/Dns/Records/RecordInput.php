<?php

namespace App\Dns\Records;

use App\ClientArea\ClientAreaProblem;
use App\Enums\DnsRecordType;
use App\Support\Localization\LocaleFormat;

/**
 * A record as a customer types it (P41): a name, a type, a value and a TTL. Everything is checked here, before
 * anything is stored or published, and the value is written the way the nameservers publish it: host names in full
 * with their final dot, IPv6 addresses shortened, TXT in quoted strings. A mistake is explained in the customer's
 * language.
 *
 * Names are relative to the zone ("www", "@" for the zone itself); a full name ending in the zone is accepted too.
 * Host names in values are always full names ("mail.example.com"), and "@" means the zone itself.
 */
final class RecordInput
{
    /**
     * @throws ClientAreaProblem
     */
    public static function parse(string $zone, string $name, DnsRecordType $type, string $value, int $ttl): RecordDraft
    {
        $owner = self::owner($name, $zone);

        if (! in_array($ttl, self::ttls(), true)) {
            throw new ClientAreaProblem(__('Choose one of the TTLs on the list.'));
        }

        $value = trim($value);

        if ($value === '') {
            throw new ClientAreaProblem(__('Write the record’s value.'));
        }

        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
            throw new ClientAreaProblem(__('The value can’t contain line breaks or other control characters.'));
        }

        $content = match ($type) {
            DnsRecordType::A => self::ipv4($value),
            DnsRecordType::AAAA => self::ipv6($value),
            DnsRecordType::CNAME => self::cname($owner, $value, $zone),
            DnsRecordType::MX => self::mx($value, $zone),
            DnsRecordType::TXT => self::txt($value),
            DnsRecordType::SRV => self::srv($owner, $value, $zone),
            DnsRecordType::CAA => self::caa($value),
            DnsRecordType::NS => self::ns($owner, $value, $zone),
            DnsRecordType::TLSA => self::tlsa($owner, $value),
        };

        return new RecordDraft($owner, $type, $ttl, $content);
    }

    /**
     * The TTLs the form offers, in seconds.
     *
     * @return list<int>
     */
    public static function ttls(): array
    {
        return array_values(array_map(intval(...), config()->array('northname.dns.ttls')));
    }

    /**
     * The offered TTL closest to $seconds (the longer one on a tie). Templates ask for TTLs Northname may not offer,
     * and Domain Connect wants the nearest one used rather than the template refused.
     */
    public static function nearestTtl(int $seconds): int
    {
        $best = null;

        foreach (self::ttls() as $ttl) {
            if ($best === null || abs($ttl - $seconds) < abs($best - $seconds) || (abs($ttl - $seconds) === abs($best - $seconds) && $ttl > $best)) {
                $best = $ttl;
            }
        }

        return $best ?? config()->integer('northname.dns.default_ttl');
    }

    /**
     * A record's name relative to the zone: "@" for the zone itself.
     *
     * @throws ClientAreaProblem
     */
    public static function owner(string $input, string $zone): string
    {
        $name = mb_strtolower(trim($input));

        if ($name === '' || $name === '@') {
            return '@';
        }

        $absolute = str_ends_with($name, '.');
        $name = rtrim($name, '.');

        if ($name === $zone) {
            return '@';
        }

        if (str_ends_with($name, '.'.$zone)) {
            $name = substr($name, 0, -strlen('.'.$zone));
        } elseif ($absolute) {
            throw new ClientAreaProblem(__(':name is not inside :zone. Write the name without the domain, for example www.', [
                'name' => $input,
                'zone' => LocaleFormat::domain($zone),
            ]));
        }

        $labels = [];

        foreach (explode('.', $name) as $index => $label) {
            // A wildcard only as the whole first label: "*" or "*.shop".
            if ($label === '*' && $index === 0) {
                $labels[] = '*';

                continue;
            }

            $ascii = self::label($label);

            if ($ascii === null) {
                throw new ClientAreaProblem(__(':name is not a name that can be used in DNS.', ['name' => $input]));
            }

            $labels[] = $ascii;
        }

        $relative = implode('.', $labels);

        if (strlen($relative.'.'.$zone) > 253) {
            throw new ClientAreaProblem(__('That name is too long for DNS.'));
        }

        // Domain Connect discovery (P63): Northname DNS publishes this record in every zone itself.
        if ($relative === '_domainconnect') {
            throw new ClientAreaProblem(__(':brand publishes the _domainconnect record itself, so it can’t be changed here.'));
        }

        return $relative;
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function ipv4(string $value): string
    {
        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new ClientAreaProblem(__(':value is not an IPv4 address, such as 192.0.2.1.', ['value' => $value]));
        }

        return $value;
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function ipv6(string $value): string
    {
        $packed = filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($value);

        if ($packed === false) {
            throw new ClientAreaProblem(__(':value is not an IPv6 address, such as 2001:db8::1.', ['value' => $value]));
        }

        return (string) inet_ntop($packed);
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function cname(string $owner, string $value, string $zone): string
    {
        if ($owner === '@') {
            throw new ClientAreaProblem(__('The domain itself can’t have a CNAME record, because its nameserver records live there too. Use A and AAAA records instead.'));
        }

        $target = self::target($value, $zone);

        if ($target === RecordText::fullName($owner, $zone).'.') {
            throw new ClientAreaProblem(__('A CNAME record can’t point at its own name.'));
        }

        return $target;
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function mx(string $value, string $zone): string
    {
        if (preg_match('/^(\d{1,5})\s+(\S+)$/', $value, $parts) !== 1) {
            throw new ClientAreaProblem(__('Write the priority and the mail server, for example 10 mail.:zone.', ['zone' => $zone]));
        }

        $priority = self::number($parts[1], 65535, __('priority'));
        $host = self::target($parts[2], $zone, allowRoot: true);

        // "0 ." says the domain receives no email at all (RFC 7505); no other priority means anything with ".".
        if ($host === '.' && $priority !== 0) {
            throw new ClientAreaProblem(__('To say the domain receives no email, write 0 . (a zero, a space and a full stop).'));
        }

        return "{$priority} {$host}";
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function txt(string $value): string
    {
        // Pasted with quotes, as many providers show it: the quotes aren't part of the text.
        $strings = RecordText::quotedStrings($value);
        $text = $strings === null ? $value : implode('', $strings);

        if (strlen($text) > 4000) {
            throw new ClientAreaProblem(__('A TXT record can hold at most :count characters.', ['count' => 4000]));
        }

        return RecordText::encodeTxt($text);
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function srv(string $owner, string $value, string $zone): string
    {
        if (preg_match('/^_[a-z0-9-]+\._[a-z0-9-]+(\.|$)/', $owner) !== 1) {
            throw new ClientAreaProblem(__('An SRV record’s name starts with the service and the protocol, for example _sip._tcp.'));
        }

        if (preg_match('/^(\d{1,5})\s+(\d{1,5})\s+(\d{1,5})\s+(\S+)$/', $value, $parts) !== 1) {
            throw new ClientAreaProblem(__('Write the priority, weight, port and server, for example 10 5 5060 sip.:zone.', ['zone' => $zone]));
        }

        $priority = self::number($parts[1], 65535, __('priority'));
        $weight = self::number($parts[2], 65535, __('weight'));
        $port = self::number($parts[3], 65535, __('port'));

        return "{$priority} {$weight} {$port} ".self::target($parts[4], $zone, allowRoot: true);
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function caa(string $value): string
    {
        if (preg_match('/^(\d{1,3})\s+([a-z0-9]+)\s+(.+)$/i', $value, $parts) !== 1) {
            throw new ClientAreaProblem(__('Write the flag, the tag and the value, for example 0 issue "letsencrypt.org".'));
        }

        $flags = (int) $parts[1];
        $tag = strtolower($parts[2]);

        if ($flags !== 0 && $flags !== 128) {
            throw new ClientAreaProblem(__('A CAA record’s flag is 0, or 128 for a critical one.'));
        }

        if (! in_array($tag, ['issue', 'issuewild', 'iodef', 'issuemail', 'issuevmc'], true)) {
            throw new ClientAreaProblem(__('A CAA record’s tag is issue, issuewild, iodef, issuemail or issuevmc.'));
        }

        $strings = RecordText::quotedStrings(trim($parts[3]));
        $text = $strings === null ? trim($parts[3]) : implode('', $strings);

        if ($text === '' && $tag !== 'issue' && $tag !== 'issuewild') {
            throw new ClientAreaProblem(__('Write the CAA record’s value.'));
        }

        return "{$flags} {$tag} ".RecordText::encodeTxt($text);
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function ns(string $owner, string $value, string $zone): string
    {
        if ($owner === '@') {
            throw new ClientAreaProblem(__('The domain’s own nameservers are ours. An NS record here hands a name below the domain to other nameservers, for example shop.'));
        }

        return self::target($value, $zone);
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function tlsa(string $owner, string $value): string
    {
        if (preg_match('/^_\d{1,5}\._(tcp|udp|sctp)(\.|$)/', $owner) !== 1) {
            throw new ClientAreaProblem(__('A TLSA record’s name starts with the port and the protocol, for example _443._tcp or _25._tcp.mail.'));
        }

        if (preg_match('/^([0-3])\s+([01])\s+([0-2])\s+([0-9a-f\s]+)$/i', $value, $parts) !== 1) {
            throw new ClientAreaProblem(__('Write the usage, selector, matching type and data, for example 3 1 1 followed by the hexadecimal digest.'));
        }

        $data = strtolower((string) preg_replace('/\s+/', '', $parts[4]));
        $length = match ($parts[3]) {
            '1' => 64,
            '2' => 128,
            default => null,
        };

        if (($length !== null && strlen($data) !== $length) || strlen($data) % 2 !== 0 || $data === '') {
            throw new ClientAreaProblem(__('The TLSA data doesn’t have the length its matching type needs.'));
        }

        return "{$parts[1]} {$parts[2]} {$parts[3]} {$data}";
    }

    /**
     * A host name in a record's value, in full with its final dot: "@" is the zone itself, and "." (the root) means
     * "none" where a record type allows it.
     *
     * @throws ClientAreaProblem
     */
    private static function target(string $value, string $zone, bool $allowRoot = false): string
    {
        $name = mb_strtolower(trim($value));

        if ($name === '@') {
            return $zone.'.';
        }

        if ($name === '.' && $allowRoot) {
            return '.';
        }

        $labels = [];

        foreach (explode('.', rtrim($name, '.')) as $label) {
            $ascii = self::label($label);

            if ($ascii === null) {
                throw new ClientAreaProblem(__(':name is not a host name.', ['name' => $value]));
            }

            $labels[] = $ascii;
        }

        if (count($labels) < 2) {
            throw new ClientAreaProblem(__('Write the host name in full, for example mail.:zone.', ['zone' => $zone]));
        }

        $host = implode('.', $labels);

        if (strlen($host) > 253) {
            throw new ClientAreaProblem(__('That name is too long for DNS.'));
        }

        return $host.'.';
    }

    /**
     * One label of a name, in ASCII (an internationalised label in its xn-- form), or null when DNS can't hold it.
     * Underscores are allowed: service names such as _dmarc and _domainkey use them.
     */
    private static function label(string $label): ?string
    {
        if ($label === '') {
            return null;
        }

        if (preg_match('/^[\x21-\x7e]+$/D', $label) !== 1) {
            $info = [];
            $ascii = idn_to_ascii($label, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46, $info);

            if (! is_string($ascii) || $ascii === '' || ($info['errors'] ?? 0) !== 0) {
                return null;
            }

            $label = strtolower($ascii);
        }

        return preg_match('/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/D', $label) === 1 ? $label : null;
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function number(string $digits, int $max, string $what): int
    {
        $number = (int) $digits;

        if ($number > $max) {
            throw new ClientAreaProblem(__('The :what can be at most :max.', ['what' => $what, 'max' => $max]));
        }

        return $number;
    }
}
