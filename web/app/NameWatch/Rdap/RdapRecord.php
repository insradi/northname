<?php

namespace App\NameWatch\Rdap;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * What a registry's public record says about a name (P65, RFC 9083): whether anybody has it, its status and dates, and
 * where its registrar's own record is. Who has it is in the answer too sometimes, and is never read.
 */
final readonly class RdapRecord
{
    /**
     * @param  list<string>  $statuses  In small letters, without spaces: "pending delete" and "pendingDelete" are the same
     * @param  string|null  $registrar  The address of the registrar's own record of the name
     */
    public function __construct(
        public bool $registered,
        public array $statuses = [],
        public ?CarbonImmutable $registeredAt = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $registrar = null,
    ) {}

    /**
     * Nobody has the name.
     */
    public static function nobody(): self
    {
        return new self(false);
    }

    /**
     * @param  array<array-key, mixed>  $answer
     */
    public static function from(array $answer): self
    {
        $statuses = [];

        foreach (is_array($answer['status'] ?? null) ? $answer['status'] : [] as $status) {
            if (is_string($status)) {
                $statuses[] = (string) preg_replace('/[^a-z]/', '', mb_strtolower($status));
            }
        }

        // A few registries answer about a name nobody has instead of saying "not found".
        if (array_intersect($statuses, ['free', 'available']) !== []) {
            return self::nobody();
        }

        return new self(true, $statuses, self::event($answer, 'registration'), self::event($answer, 'expiration'), self::registrarOf($answer));
    }

    public function is(string ...$statuses): bool
    {
        return array_intersect($statuses, $this->statuses) !== [];
    }

    /**
     * The date of one event, such as "expiration", or null when the answer doesn't have it.
     *
     * @param  array<array-key, mixed>  $answer
     */
    public static function event(array $answer, string $action): ?CarbonImmutable
    {
        foreach (is_array($answer['events'] ?? null) ? $answer['events'] : [] as $event) {
            $name = is_array($event) ? $event['eventAction'] ?? null : null;
            $date = is_array($event) ? $event['eventDate'] ?? null : null;

            if (! is_string($name) || ! is_string($date) || mb_strtolower(trim($name)) !== $action) {
                continue;
            }

            try {
                $at = CarbonImmutable::parse($date)->utc();
            } catch (Throwable) {
                return null;
            }

            // Some write "never" as a year like 9999, and names can't be registered for more than ten.
            return $at->year < 1980 || $at->gt(now()->addYears(12)) ? null : $at;
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $answer
     */
    private static function registrarOf(array $answer): ?string
    {
        foreach (is_array($answer['links'] ?? null) ? $answer['links'] : [] as $link) {
            $href = is_array($link) && ($link['rel'] ?? null) === 'related' ? $link['href'] ?? null : null;

            if (is_string($href) && str_starts_with($href, 'https://') && str_contains($href, '/domain/')) {
                return $href;
            }
        }

        return null;
    }
}
