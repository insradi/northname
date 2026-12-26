<?php

namespace App\Tools\Whois;

use App\NameWatch\Rdap\RdapRecord;
use App\Registry\Ax\AxWhoisRecord;
use App\Registry\Data\Nameserver;
use Carbon\CarbonImmutable;

/**
 * What a registry publishes about a domain, as the WHOIS lookup shows it (P70). resources/js/whois.js reads the same out of an
 * answer the reader's own browser got.
 *
 * Of the holder only the name is read, and only where the registry publishes one: that is so for organisations, as a rule.
 */
final readonly class WhoisRecord
{
    /**
     * @param  list<string>  $statuses  As the registry writes them, in small letters: "client transfer prohibited"
     * @param  list<string>  $nameservers
     * @param  bool|null  $signed  Whether the registry has a DS record for it; null when it doesn't say
     */
    public function __construct(
        public ?CarbonImmutable $registeredAt = null,
        public ?CarbonImmutable $changedAt = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $registrar = null,
        public ?string $holder = null,
        public array $statuses = [],
        public array $nameservers = [],
        public ?bool $signed = null,
    ) {}

    /**
     * An answer in the format of RDAP (RFC 9083).
     *
     * @param  array<array-key, mixed>  $answer
     */
    public static function fromRdap(array $answer): self
    {
        $signed = is_array($answer['secureDNS'] ?? null) ? $answer['secureDNS']['delegationSigned'] ?? null : null;

        return new self(
            registeredAt: RdapRecord::event($answer, 'registration'),
            changedAt: RdapRecord::event($answer, 'last changed'),
            expiresAt: RdapRecord::event($answer, 'expiration'),
            registrar: self::nameOf($answer, 'registrar'),
            holder: self::nameOf($answer, 'registrant'),
            statuses: array_values(array_map(fn (string $status): string => mb_strtolower(trim($status)), array_filter(self::items($answer, 'status'), is_string(...)))),
            nameservers: array_values(array_filter(array_map(
                fn (mixed $server): string => is_array($server) && is_string($server['ldhName'] ?? null) ? mb_strtolower(rtrim($server['ldhName'], '.')) : '',
                self::items($answer, 'nameservers'),
            ))),
            signed: is_bool($signed) ? $signed : null,
        );
    }

    /**
     * An answer of whois.ax.
     */
    public static function fromAx(AxWhoisRecord $record): self
    {
        return new self(
            registeredAt: $record->createdAt,
            expiresAt: $record->expiresAt,
            registrar: $record->registrar,
            statuses: $record->registryLock ? ['server transfer prohibited'] : [],
            nameservers: array_map(fn (Nameserver $server): string => $server->hostname, $record->nameservers),
        );
    }

    /**
     * The name of whoever has a role, from their business card (jCard, RFC 7095).
     *
     * @param  array<array-key, mixed>  $answer
     */
    private static function nameOf(array $answer, string $role): ?string
    {
        foreach (self::items($answer, 'entities') as $entity) {
            if (! is_array($entity) || ! in_array($role, self::items($entity, 'roles'), true)) {
                continue;
            }

            $card = is_array($entity['vcardArray'] ?? null) && is_array($entity['vcardArray'][1] ?? null) ? $entity['vcardArray'][1] : [];

            foreach (['org', 'fn'] as $wanted) {
                foreach ($card as $property) {
                    $value = is_array($property) && ($property[0] ?? null) === $wanted ? $property[3] ?? null : null;

                    if (is_string($value) && trim($value) !== '' && ! str_contains(mb_strtolower($value), 'redacted')) {
                        return trim($value);
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $from
     * @return array<array-key, mixed>
     */
    private static function items(array $from, string $key): array
    {
        return is_array($from[$key] ?? null) ? $from[$key] : [];
    }
}
