<?php

namespace App\Health;

use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Tls\TlsProbe;
use App\Models\Domain;
use App\Registry\Data\DnskeyData;
use App\Registry\Data\DsData;
use App\Support\PublicAddress;

/**
 * What one health check run knows so far (P64), shared by the checks in order: the delegation the parent zone
 * publishes, the nameservers that answered, the website's addresses. A deadline keeps the whole run inside a queue
 * job's time; a check that runs out of time says so instead of guessing.
 *
 * The free tools (P70) check domains that aren't ours: then there is no `$domain`, and only what the DNS says counts.
 */
final class HealthContext
{
    /** Whether the parent zone delegates the domain at all; null while unknown. */
    public ?bool $delegated = null;

    /** @var list<string> The nameservers the parent zone hands the domain to */
    public array $delegation = [];

    /** @var array<string, list<string>> Addresses the parent gave for nameservers inside the domain (glue) */
    public array $glue = [];

    /** @var list<string> Addresses of nameservers that answered for the zone */
    public array $answering = [];

    /** @var array{apex: list<string>, www: list<string>}|null The website's addresses, once looked up */
    public ?array $web = null;

    /** @var list<DsData>|null The DS records of the parent zone, once it was asked and answered */
    public ?array $ds = null;

    /** @var list<DnskeyData>|null The keys the domain's own nameservers have, once one was asked and answered */
    public ?array $keys = null;

    public ?MailRecordsSeen $mail = null;

    /**
     * @param  Domain|null  $domain  One of ours, or null for any other
     * @param  list<string>  $parents  The parent zone's own nameservers
     */
    public function __construct(
        public readonly ?Domain $domain,
        public readonly string $name,
        public readonly string $parent,
        public readonly array $parents,
        public readonly DnsLookup $dns,
        public readonly TlsProbe $tls,
        private readonly float $deadline,
    ) {}

    /**
     * Whether this much time is left before the deadline.
     *
     * @phpstan-impure
     */
    public function hasTime(float $seconds = 5.0): bool
    {
        return microtime(true) + $seconds < $this->deadline;
    }

    /**
     * The addresses $name resolves to, following CNAME records; null when the resolver couldn't say.
     *
     * @return list<string>|null
     */
    public function addresses(string $name): ?array
    {
        $found = [];
        $reached = false;

        foreach (['A', 'AAAA'] as $type) {
            $answer = $this->dns->resolve($name, $type);

            if ($answer->reached() && $answer->status !== DnsAnswer::SERVFAIL) {
                $reached = true;
            }

            array_push($found, ...$answer->data($type));
        }

        return $reached ? array_values(array_unique($found)) : null;
    }

    /**
     * An address anyone on the internet can reach: not private, loopback, link-local or reserved.
     */
    public static function isPublic(string $address): bool
    {
        return PublicAddress::is($address);
    }

    /**
     * Host names as a set: lower case, without the final dot, sorted.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function hostSet(array $names): array
    {
        $set = array_values(array_unique(array_map(fn (string $name): string => strtolower(rtrim(trim($name), '.')), $names)));
        sort($set);

        return $set;
    }
}
