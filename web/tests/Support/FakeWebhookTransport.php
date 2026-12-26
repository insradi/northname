<?php

namespace Tests\Support;

use App\Api\Webhooks\WebhookProblem;
use App\Api\Webhooks\WebhookTransport;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\FakeDnsLookup;

/**
 * Customers' servers in memory (P74): what each delivery carried, and what the servers answer.
 */
final class FakeWebhookTransport implements WebhookTransport
{
    /** @var list<array{url: string, addresses: list<string>, headers: array<string, string>, body: string}> */
    public array $sent = [];

    /** The status they answer with, or why they don't. */
    public int|string $answer = 200;

    /**
     * With DNS where each of these names leads to a public address.
     */
    public static function install(string ...$hosts): self
    {
        $dns = new FakeDnsLookup;

        foreach ($hosts as $host) {
            $dns->onResolver($host, 'A', FakeDnsLookup::answer($host, ['A' => ['8.8.4.4']]));
        }

        app()->instance(DnsLookup::class, $dns);
        $transport = new self;
        app()->instance(WebhookTransport::class, $transport);

        return $transport;
    }

    public function post(string $url, array $addresses, array $headers, string $body): int
    {
        $this->sent[] = ['url' => $url, 'addresses' => $addresses, 'headers' => $headers, 'body' => $body];

        return is_int($this->answer) ? $this->answer : throw new WebhookProblem($this->answer);
    }

    /**
     * What was sent of one type, decoded.
     *
     * @return list<array<string, mixed>>
     */
    public function of(string $type): array
    {
        $events = array_map(fn (array $sent): array => (array) json_decode($sent['body'], true), $this->sent);

        return array_values(array_filter($events, fn (array $event): bool => $event['type'] === $type));
    }

    /**
     * The types that were sent, in order.
     *
     * @return list<string>
     */
    public function types(): array
    {
        return array_map(fn (array $sent): string => (string) (json_decode($sent['body'], true)['type'] ?? ''), $this->sent);
    }
}
