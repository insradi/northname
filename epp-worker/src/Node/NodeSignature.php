<?php

namespace Northname\EppWorker\Node;

/**
 * HMAC-SHA256 signing for the node API, byte for byte the same as server's App\Node\NodeSignature
 * (docs/node-protocol.md §3).
 *
 * Request:  METHOD \n PATH \n TIMESTAMP \n NONCE \n sha256(body)
 * Response: STATUS \n request NONCE \n sha256(body)
 */
final class NodeSignature
{
    public const HEADER_TIMESTAMP = 'X-Node-Timestamp';

    public const HEADER_NONCE = 'X-Node-Nonce';

    public const HEADER_SIGNATURE = 'X-Node-Signature';

    public const HEADER_RESPONSE_SIGNATURE = 'X-Server-Signature';

    public static function requestPayload(string $method, string $path, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", [strtoupper($method), '/'.ltrim($path, '/'), $timestamp, $nonce, hash('sha256', $body)]);
    }

    public static function responsePayload(int $status, string $nonce, string $body): string
    {
        return implode("\n", [(string) $status, $nonce, hash('sha256', $body)]);
    }

    public static function sign(string $secret, string $payload): string
    {
        return hash_hmac('sha256', $payload, $secret);
    }

    public static function verify(string $secret, string $payload, string $signature): bool
    {
        return hash_equals(self::sign($secret, $payload), strtolower($signature));
    }
}
