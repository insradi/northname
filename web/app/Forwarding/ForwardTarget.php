<?php

namespace App\Forwarding;

use App\ClientArea\ClientAreaProblem;
use App\Support\Localization\LocaleFormat;

/**
 * Where visitors are sent (P61): an address as somebody types it, checked and escaped. It becomes part of the service
 * box's configuration, where a quote or a dollar sign would be an instruction, so only plain address characters are
 * left in it.
 */
final class ForwardTarget
{
    /**
     * @throws ClientAreaProblem
     */
    public static function parse(string $input): string
    {
        $address = trim($input);

        if ($address === '') {
            throw new ClientAreaProblem(__('Write the address to send visitors to.'));
        }

        if (! mb_check_encoding($address, 'UTF-8') || preg_match('/[\s\p{C}]/u', $address) === 1) {
            throw new ClientAreaProblem(__('The address can’t contain spaces.'));
        }

        // "example.org/shop" is how people write an address.
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $address) !== 1) {
            $address = 'https://'.$address;
        }

        if (preg_match('~^(https?)://([^/?#]+)([^?#]*)(\?[^#]*)?(#.*)?$~i', $address, $parts) !== 1) {
            throw self::notAnAddress();
        }

        if (str_contains($parts[2], '@')) {
            throw new ClientAreaProblem(__('The address can’t have a user name or password in it.'));
        }

        if (preg_match('/^([^:\[\]]+)(?::(\d{1,5}))?$/', $parts[2], $server) !== 1) {
            throw self::notAnAddress();
        }

        $host = LocaleFormat::domainToAscii($server[1]);
        $port = isset($server[2]) ? (int) $server[2] : null;

        // A last part of digits is an IP address, which has no name to put on a certificate.
        if ($host === null || preg_match('/\.\d+$/', $host) === 1 || ($port !== null && ($port < 1 || $port > 65535))) {
            throw self::notAnAddress();
        }

        $scheme = strtolower($parts[1]);
        $target = $scheme.'://'.$host
            .($port === null || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':'.$port)
            .self::escape($parts[3]);

        foreach ([4 => '?', 5 => '#'] as $part => $mark) {
            if (($parts[$part] ?? '') !== '') {
                $target .= $mark.self::escape(substr($parts[$part], 1));
            }
        }

        $max = config()->integer('northname.forwarding.max_target_length');

        if (strlen($target) > $max) {
            throw new ClientAreaProblem(__('The address can be at most :count characters long.', ['count' => $max]));
        }

        return $target;
    }

    public static function host(string $target): string
    {
        return strtolower((string) parse_url($target, PHP_URL_HOST));
    }

    /**
     * Whether what the visitor typed after the name can be put behind the address: not when it ends in a question of
     * its own (?...) or names a place on the page (#...).
     */
    public static function takesPath(string $target): bool
    {
        return strpbrk($target, '?#') === false;
    }

    /**
     * Where a visitor who opens $uri ("/", "/shop?item=1") ends up. The front page leads to exactly the address the
     * customer wrote.
     */
    public static function location(string $target, bool $keepPath, string $uri = '/'): string
    {
        return $keepPath && $uri !== '/' ? rtrim($target, '/').$uri : $target;
    }

    /**
     * The same as a value in nginx's configuration: `$nn_path` is what the visitor asked for, or nothing for the front
     * page (infra/scripts/15-service-box.sh).
     */
    public static function nginx(string $target, bool $keepPath): string
    {
        if (! $keepPath) {
            return $target;
        }

        return str_ends_with($target, '/') ? rtrim($target, '/').'$request_uri' : $target.'$nn_path';
    }

    /**
     * The address for people: an internationalised name in its own letters.
     */
    public static function readable(string $target): string
    {
        $host = self::host($target);

        return $host === '' ? $target : (string) preg_replace('~://'.preg_quote($host, '~').'~', '://'.LocaleFormat::domain($host), $target, 1);
    }

    /**
     * Everything but the characters addresses are made of in %XX; what is escaped already stays as it is.
     */
    private static function escape(string $part): string
    {
        return (string) preg_replace_callback(
            '~%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9._\~!&()*+,;=:@/?%-]~',
            fn (array $match): string => rawurlencode($match[0]),
            $part,
        );
    }

    private static function notAnAddress(): ClientAreaProblem
    {
        return new ClientAreaProblem(__('Write a web address, such as https://www.example.com/shop.'));
    }
}
