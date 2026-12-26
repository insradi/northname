<?php

namespace App\Dns\DomainConnect;

use App\Dns\Templates\Template;
use App\Models\DnsZone;
use App\Models\Domain;

/**
 * A service's link to apply its template to one of the customer's zones (Domain Connect's synchronous flow, P63),
 * checked by SyncRequests: the template is approved, the signature holds when the template needs one, the address to
 * return to is allowed, and the domain is the customer's, on Northname DNS.
 */
final readonly class SyncRequest
{
    /**
     * @param  array<string, string>  $values  The template's variables, as the service sent them
     * @param  list<string>|null  $groups  The groups of records to apply; null for all
     * @param  string|null  $redirectUri  Where to send the customer afterwards, already checked
     */
    public function __construct(
        public Template $template,
        public Domain $domain,
        public DnsZone $zone,
        public string $host,
        public array $values,
        public ?array $groups,
        public ?string $redirectUri,
        public ?string $state,
        public bool $signed,
    ) {}

    /**
     * Back to the service once the template is applied.
     */
    public function doneUrl(): ?string
    {
        return $this->redirectUri === null ? null : self::withParameters($this->redirectUri, ['state' => $this->state]);
    }

    /**
     * Back to the service without changes: `error` is Domain Connect's (OAuth's) error code.
     */
    public function errorUrl(string $error, ?string $description = null): ?string
    {
        return $this->redirectUri === null ? null : self::withParameters($this->redirectUri, [
            'error' => $error,
            'error_description' => $description,
            'state' => $this->state,
        ]);
    }

    /**
     * @param  array<string, string|null>  $parameters  Null ones are left out
     */
    public static function withParameters(string $url, array $parameters): string
    {
        $query = http_build_query(array_filter($parameters, fn (?string $value): bool => $value !== null), '', '&', PHP_QUERY_RFC3986);

        if ($query === '') {
            return $url;
        }

        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);

        return $base.(str_contains($base, '?') ? '&' : '?').$query.($fragment === null ? '' : '#'.$fragment);
    }
}
