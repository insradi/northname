<?php

namespace App\Mail\Ses;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks that a message really comes from Amazon SNS (P44), the way AWS documents it: the signing certificate must be
 * served over HTTPS by an sns.<region>.amazonaws.com host, and the message's fields, in SNS's own order, must verify
 * with its key (SHA1 for SignatureVersion 1, SHA256 for 2). Nothing unverified is acted on.
 */
class SnsVerifier
{
    private const CERTIFICATE_HOST = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/';

    /**
     * @param  array<string, mixed>  $message
     */
    public function verify(array $message): bool
    {
        $signature = base64_decode(self::text($message, 'Signature'), true);
        $version = self::text($message, 'SignatureVersion');
        $certificateUrl = self::text($message, 'SigningCertURL');

        if ($signature === false || $signature === '' || ! in_array($version, ['1', '2'], true) || ! self::trustedUrl($certificateUrl, '.pem')) {
            return false;
        }

        $certificate = $this->certificate($certificateUrl);
        $key = $certificate === null ? false : openssl_pkey_get_public($certificate);

        if ($key === false) {
            return false;
        }

        $algorithm = $version === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

        return openssl_verify(self::stringToSign($message), $signature, $key, $algorithm) === 1;
    }

    /**
     * An address SNS itself serves: HTTPS on an sns.<region>.amazonaws.com host. Used for the certificate and for
     * confirming a subscription, so the app never fetches a URL a forged message chose.
     */
    public static function trustedUrl(string $url, ?string $pathEnding = null): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }

        if (preg_match(self::CERTIFICATE_HOST, $parts['host'] ?? '') !== 1) {
            return false;
        }

        return $pathEnding === null || str_ends_with($parts['path'] ?? '', $pathEnding);
    }

    /**
     * The fields SNS signs, each as "Name\nvalue\n", in the order AWS gives for the message's type.
     *
     * @param  array<string, mixed>  $message
     */
    public static function stringToSign(array $message): string
    {
        $fields = self::text($message, 'Type') === 'Notification'
            ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

        $string = '';

        foreach ($fields as $field) {
            // A notification without a subject leaves the field out altogether.
            if ($field === 'Subject' && ! array_key_exists('Subject', $message)) {
                continue;
            }

            $string .= $field."\n".self::text($message, $field)."\n";
        }

        return $string;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    public static function text(array $message, string $key): string
    {
        $value = $message[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    private function certificate(string $url): ?string
    {
        try {
            $pem = Cache::remember('sns-certificate:'.sha1($url), now()->addDay(), function () use ($url): string {
                return Http::timeout(10)->get($url)->throw()->body();
            });
        } catch (Throwable) {
            return null;
        }

        return str_contains($pem, 'BEGIN CERTIFICATE') ? $pem : null;
    }
}
