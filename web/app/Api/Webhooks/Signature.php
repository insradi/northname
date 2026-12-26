<?php

namespace App\Api\Webhooks;

use App\Models\WebhookEndpoint;

/**
 * How a customer's server knows that a delivery is ours, and new (P74): an HMAC with SHA-256 over the event's ID, the time and
 * the body, written the way of the open Standard Webhooks scheme, for which most languages have a library.
 */
final class Signature
{
    private const PREFIX = 'whsec_';

    public static function newSecret(): string
    {
        return self::PREFIX.base64_encode(random_bytes(32));
    }

    /**
     * With the webhook's secret and, for a while after it was changed, with the one before too.
     *
     * @return array<string, string>
     */
    public static function headers(WebhookEndpoint $webhook, string $id, int $time, string $body): array
    {
        $secrets = [$webhook->secret];

        if ($webhook->previous_secret !== null && $webhook->previous_secret_until?->isFuture() === true) {
            $secrets[] = $webhook->previous_secret;
        }

        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $time,
            'webhook-signature' => implode(' ', array_map(fn (string $secret): string => self::sign($secret, $id, $time, $body), $secrets)),
        ];
    }

    public static function sign(#[\SensitiveParameter] string $secret, string $id, int $time, string $body): string
    {
        $key = (string) base64_decode(substr($secret, strlen(self::PREFIX)), true);

        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$time}.{$body}", $key, true));
    }
}
