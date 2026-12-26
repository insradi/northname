<?php

namespace App\Health\Tls;

use App\Enums\TlsState;
use App\Support\PublicAddress;
use Carbon\CarbonImmutable;
use OpenSSLCertificate;

/**
 * Connects to a website on port 443 the way a browser does (P64): with the name as SNI, checking the chain against
 * the system's certificate authorities and the name against the certificate. When that fails, a second look without
 * checking tells why: expired, another name, or not trusted. It never connects to a private or reserved address, so
 * a customer's records can't point it inside Northname's own network.
 */
class StreamTlsProbe implements TlsProbe
{
    private const SECONDS = 5;

    public function inspect(string $host, string $address): TlsResult
    {
        if (! PublicAddress::is($address)) {
            return new TlsResult(TlsState::None);
        }

        $target = str_contains($address, ':') ? '['.$address.']' : $address;
        $verified = $this->certificate($target, $host, true);

        if ($verified !== null) {
            return $this->result(TlsState::Valid, $verified);
        }

        $seen = $this->certificate($target, $host, false);

        if ($seen === null) {
            return new TlsResult(TlsState::None);
        }

        $result = $this->result(TlsState::Untrusted, $seen);

        return match (true) {
            $result->expiresAt !== null && $result->expiresAt->isPast() => $this->result(TlsState::Expired, $seen),
            ! self::covers($result->names, $host) => $this->result(TlsState::NameMismatch, $seen),
            default => $result,
        };
    }

    /**
     * Whether a certificate for $names is valid for $host: exactly, or through a wildcard for one label.
     *
     * @param  list<string>  $names
     */
    public static function covers(array $names, string $host): bool
    {
        $host = strtolower($host);

        foreach ($names as $name) {
            $name = strtolower($name);

            if ($name === $host || (str_starts_with($name, '*.') && substr_count($host, '.') === substr_count($name, '.') && str_ends_with($host, substr($name, 1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The certificate the site presented, parsed; null when no TLS connection could be made.
     *
     * @return array<string, mixed>|null
     */
    private function certificate(string $target, string $host, bool $verify): ?array
    {
        $context = stream_context_create(['ssl' => [
            'peer_name' => $host,
            'SNI_enabled' => true,
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'allow_self_signed' => ! $verify,
            'capture_peer_cert' => true,
        ]]);

        $timeout = (string) ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', (string) self::SECONDS);
        set_error_handler(fn (): bool => true);

        try {
            $client = stream_socket_client("ssl://{$target}:443", $code, $message, self::SECONDS, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
            ini_set('default_socket_timeout', $timeout);
        }

        if ($client === false) {
            return null;
        }

        $options = stream_context_get_params($client)['options'];
        fclose($client);
        $certificate = $options['ssl']['peer_certificate'] ?? null;
        $parsed = $certificate instanceof OpenSSLCertificate ? openssl_x509_parse($certificate) : false;

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * @param  array<string, mixed>  $certificate
     */
    private function result(TlsState $state, array $certificate): TlsResult
    {
        $names = [];
        $alternatives = $certificate['extensions']['subjectAltName'] ?? null;

        foreach (is_string($alternatives) ? explode(',', $alternatives) : [] as $entry) {
            $entry = trim($entry);

            if (str_starts_with($entry, 'DNS:')) {
                $names[] = substr($entry, 4);
            }
        }

        $subject = $certificate['subject']['CN'] ?? null;

        if ($names === [] && is_string($subject)) {
            $names[] = $subject;
        }

        $expires = $certificate['validTo_time_t'] ?? null;
        $issuer = $certificate['issuer']['O'] ?? $certificate['issuer']['CN'] ?? null;

        return new TlsResult(
            $state,
            is_int($expires) ? CarbonImmutable::createFromTimestampUTC($expires) : null,
            $names,
            is_string($issuer) ? $issuer : null,
        );
    }
}
