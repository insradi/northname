<?php

namespace App\Dns\Templates;

use App\Enums\DnsTemplateCategory;
use InvalidArgumentException;

/**
 * A DNS template (P63), in the Domain Connect template format: records with %variables%, plus what the protocol says
 * about signing and redirects. Two sources:
 *
 * - built-in (`resources/dns-templates`), Northname's own, with a `northname` block: the category, the service's
 *   documentation, when it was checked and how to ask for each variable;
 * - Domain Connect, imported by staff (DomainConnectTemplate), which services use to set up DNS from their side.
 */
final readonly class Template
{
    public const BUILT_IN = 'builtin';

    public const DOMAIN_CONNECT = 'domain_connect';

    /** Variables every template may use without declaring them. */
    public const RESERVED_VARIABLES = ['domain', 'host', 'fqdn'];

    /** A variable in a record's field. Names are case-sensitive (Domain Connect). */
    public const VARIABLE = '/%([A-Za-z0-9_-]+)%/';

    /**
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, TemplateVariable>  $variables
     */
    public function __construct(
        public string $source,
        public string $providerId,
        public string $providerName,
        public string $serviceId,
        public string $serviceName,
        public int $version,
        public string $description,
        public array $records,
        public array $variables,
        public bool $hostRequired = false,
        public ?DnsTemplateCategory $category = null,
        public ?string $docsUrl = null,
        public ?string $checked = null,
        public ?string $syncPubKeyDomain = null,
        public ?string $syncRedirectDomain = null,
        public bool $warnPhishing = false,
        public bool $syncBlock = false,
        public ?string $logoUrl = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data  The template's JSON, decoded
     *
     * @throws InvalidArgumentException When something the engine relies on is missing
     */
    public static function fromArray(array $data, string $source): self
    {
        foreach (['providerId', 'providerName', 'serviceId', 'serviceName'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                throw new InvalidArgumentException("The template has no {$field}.");
            }
        }

        $records = [];

        foreach (is_array($data['records'] ?? null) ? $data['records'] : [] as $record) {
            if (! is_array($record) || ! is_string($record['type'] ?? null)) {
                throw new InvalidArgumentException('Every record of the template needs a type.');
            }

            $clean = [];

            foreach ($record as $key => $value) {
                $clean[(string) $key] = $value;
            }

            $records[] = $clean;
        }

        if ($records === []) {
            throw new InvalidArgumentException('The template has no records.');
        }

        $northname = is_array($data['northname'] ?? null) ? $data['northname'] : [];
        $variables = [];

        foreach (is_array($northname['variables'] ?? null) ? $northname['variables'] : [] as $name => $variable) {
            $variables[(string) $name] = TemplateVariable::fromArray((string) $name, is_array($variable) ? $variable : []);
        }

        // A Domain Connect template declares no variables: every %name% in it is one, filled in by the service.
        if ($northname === []) {
            foreach (self::namesIn($records) as $name) {
                $variables[$name] = new TemplateVariable($name, 'record_value');
            }
        }

        return new self(
            source: $source,
            providerId: (string) $data['providerId'],
            providerName: (string) $data['providerName'],
            serviceId: (string) $data['serviceId'],
            serviceName: (string) $data['serviceName'],
            version: is_int($data['version'] ?? null) ? $data['version'] : 1,
            description: is_string($data['description'] ?? null) ? $data['description'] : '',
            records: $records,
            variables: $variables,
            hostRequired: ($data['hostRequired'] ?? false) === true,
            category: is_string($northname['category'] ?? null) ? DnsTemplateCategory::tryFrom($northname['category']) : null,
            docsUrl: is_string($northname['docs'] ?? null) ? $northname['docs'] : null,
            checked: is_string($northname['checked'] ?? null) ? $northname['checked'] : null,
            syncPubKeyDomain: is_string($data['syncPubKeyDomain'] ?? null) && $data['syncPubKeyDomain'] !== '' ? strtolower($data['syncPubKeyDomain']) : null,
            syncRedirectDomain: is_string($data['syncRedirectDomain'] ?? null) && $data['syncRedirectDomain'] !== '' ? strtolower($data['syncRedirectDomain']) : null,
            warnPhishing: ($data['warnPhishing'] ?? false) === true,
            syncBlock: ($data['syncBlock'] ?? false) === true,
            logoUrl: is_string($data['logoUrl'] ?? null) ? $data['logoUrl'] : null,
        );
    }

    /**
     * Where the template is found: `builtin/<serviceId>` or `<providerId>/<serviceId>`.
     */
    public function key(): string
    {
        return $this->source === self::BUILT_IN ? 'builtin/'.$this->serviceId : $this->providerId.'/'.$this->serviceId;
    }

    /**
     * Every %variable% the records use, apart from domain, host and fqdn, in the order they first appear.
     *
     * @return list<string>
     */
    public function variableNames(): array
    {
        return self::namesIn($this->records);
    }

    /**
     * The variables one record uses, apart from domain, host and fqdn.
     *
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    public static function variablesIn(array $record): array
    {
        return self::namesIn([$record]);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<string>
     */
    private static function namesIn(array $records): array
    {
        $names = [];

        foreach ($records as $record) {
            foreach ($record as $value) {
                if (! is_string($value)) {
                    continue;
                }

                preg_match_all(self::VARIABLE, $value, $matches);

                foreach ($matches[1] as $name) {
                    if (! in_array($name, self::RESERVED_VARIABLES, true) && ! in_array($name, $names, true)) {
                        $names[] = $name;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * The record types the template uses.
     *
     * @return list<string>
     */
    public function recordTypes(): array
    {
        return array_values(array_unique(array_map(fn (array $record): string => strtoupper((string) $record['type']), $this->records)));
    }
}
