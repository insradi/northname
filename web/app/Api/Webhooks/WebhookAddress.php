<?php

namespace App\Api\Webhooks;

use App\ClientArea\ClientAreaProblem;
use App\Health\Dns\DnsLookup;
use App\Support\Localization\LocaleFormat;
use App\Support\PublicAddress;

/**
 * Where a webhook goes (P74). A customer has our server open a connection to an address of their choosing, so it is held to
 * what a public web address is: HTTPS, a name, one of the usual ports, and never anything inside a private network. The name is
 * looked up before every try, and the connection goes to exactly the addresses that were looked at (WebhookTransport).
 */
class WebhookAddress
{
    public function __construct(private readonly DnsLookup $dns) {}

    /**
     * What somebody typed, checked and written out in full.
     *
     * @throws ClientAreaProblem
     */
    public static function clean(string $typed): string
    {
        $url = trim($typed);
        $parts = parse_url($url);

        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || preg_match('/[\s\x00-\x1f\x7f"<>\\\\]/', $url) === 1) {
            throw new ClientAreaProblem(__('Write a whole address that starts with https://.'));
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new ClientAreaProblem(__('Leave out passwords and everything after #. The signature tells your server that we are the sender.'));
        }

        $typedHost = $parts['host'] ?? '';
        $host = filter_var(trim($typedHost, '[]'), FILTER_VALIDATE_IP) === false ? LocaleFormat::domainToAscii($typedHost) : null;

        if ($host === null) {
            throw new ClientAreaProblem(__('Write the name of your server, such as shop.example.com. An IP address isn’t enough.'));
        }

        $port = $parts['port'] ?? 443;

        if (! in_array($port, self::ports(), true)) {
            throw new ClientAreaProblem(__('Your server has to answer on one of these ports: :ports.', ['ports' => implode(', ', self::ports())]));
        }

        $clean = 'https://'.$host.($port === 443 ? '' : ":{$port}").($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        if (strlen($clean) > 500) {
            throw new ClientAreaProblem(__('That address is too long.'));
        }

        return $clean;
    }

    /**
     * The public addresses the webhook's name has right now.
     *
     * @return list<string>
     *
     * @throws WebhookProblem
     */
    public function resolve(string $url): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $addresses = [...$this->dns->resolve($host, 'A')->data('A'), ...$this->dns->resolve($host, 'AAAA')->data('AAAA')];

        if ($addresses === []) {
            throw new WebhookProblem(WebhookProblem::NO_ADDRESS);
        }

        foreach ($addresses as $address) {
            // One that isn't public is enough to turn all of them down: no server has a good reason to list it.
            if (! self::isPublic($address)) {
                throw new WebhookProblem(WebhookProblem::NOT_PUBLIC);
            }
        }

        return $addresses;
    }

    /**
     * On the public internet, also when an IPv6 address only wraps an IPv4 one (mapped, NAT64, 6to4).
     */
    public static function isPublic(string $address): bool
    {
        return PublicAddress::is($address);
    }

    /**
     * @return list<int>
     */
    private static function ports(): array
    {
        return array_values(array_map(intval(...), config()->array('northname.webhooks.ports')));
    }
}
