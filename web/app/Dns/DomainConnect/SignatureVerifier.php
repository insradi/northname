<?php

namespace App\Dns\DomainConnect;

use Illuminate\Support\Facades\Cache;

/**
 * Checks the signature on a Domain Connect link (P63). A template with `syncPubKeyDomain` must be applied only through
 * links its service signed: RS256 over the query string without `sig` and `key`, the public key in TXT records at
 * `{key}.{syncPubKeyDomain}` ("p=1,a=RS256,d=…", in as many parts as it takes, joined in the order of `p`).
 */
class SignatureVerifier
{
    public function __construct(private readonly TxtLookup $dns) {}

    /**
     * The query string a signature covers: everything after "?" as received, without the sig and key parameters.
     */
    public static function signedPart(string $query): string
    {
        $pairs = array_filter(
            explode('&', $query),
            fn (string $pair): bool => $pair !== '' && ! str_starts_with($pair, 'sig=') && ! str_starts_with($pair, 'key='),
        );

        return implode('&', $pairs);
    }

    /**
     * @param  string  $query  The raw query string, sig and key included or not
     * @param  string  $signature  The `sig` parameter, URL-decoded
     * @param  string  $key  The `key` parameter: where under $domain the public key is
     * @param  string  $domain  The template's syncPubKeyDomain
     */
    public function verify(string $query, string $signature, string $key, string $domain): bool
    {
        $pem = $this->publicKey($key, $domain);
        $raw = base64_decode(strtr(trim($signature), '-_ ', '+/+'), true);

        if ($pem === null || $raw === false || $raw === '') {
            return false;
        }

        $publicKey = openssl_pkey_get_public($pem);

        return $publicKey !== false && openssl_verify(self::signedPart($query), $raw, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * The public key published at `{key}.{domain}`, as PEM; null when there is none. Kept for a few minutes, so a
     * service's links don't each cost a DNS lookup.
     */
    public function publicKey(string $key, string $domain): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,63}(\.[A-Za-z0-9_-]{1,63})*$/', $key) !== 1 || strlen($key.'.'.$domain) > 253) {
            return null;
        }

        $name = strtolower($key.'.'.$domain);
        $cached = Cache::get('domain-connect:key:'.$name);

        if (is_string($cached)) {
            return $cached;
        }

        $pem = $this->assemble($this->dns->txt($name));

        if ($pem !== null) {
            Cache::put('domain-connect:key:'.$name, $pem, now()->addMinutes(config()->integer('northname.dns.domain_connect.key_cache_minutes')));
        }

        return $pem;
    }

    /**
     * @param  list<string>  $records
     */
    private function assemble(array $records): ?string
    {
        $parts = [];

        foreach ($records as $record) {
            $fields = [];

            foreach (explode(',', $record) as $pair) {
                $halves = explode('=', $pair, 2);

                if (count($halves) === 2) {
                    $fields[strtolower(trim($halves[0]))] = trim($halves[1]);
                }
            }

            if (($fields['a'] ?? 'RS256') !== 'RS256' || ! ctype_digit($fields['p'] ?? '') || ($fields['d'] ?? '') === '') {
                continue;
            }

            $parts[(int) $fields['p']] = (string) preg_replace('/\s+/', '', $fields['d']);
        }

        if ($parts === []) {
            return null;
        }

        ksort($parts);

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(implode('', $parts), 64, "\n")."-----END PUBLIC KEY-----\n";
    }
}
