<?php

namespace App\Dns\Templates;

use App\ClientArea\ClientAreaProblem;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordInput;
use App\Dns\Records\RecordRules;
use App\Dns\Records\RecordText;
use App\Dns\Records\SpfRecord;
use App\Enums\DnsRecordType;
use App\Support\Localization\LocaleFormat;

/**
 * What applying a DNS template (P63) would change in a zone, worked out without touching it. The rules are Domain
 * Connect's (the specification and DomainConnectApplyZone), so a template does here what it does at other providers:
 *
 * - `host` is relative to the name the template is applied to (the domain, or a name below it) unless it ends in a
 *   dot; `pointsTo` and `data` are absolute, and "@" in `pointsTo` is the name applied to;
 * - a new record takes out the records it can't live with: A and AAAA take out A, AAAA and CNAME; MX and SRV their
 *   own kind; TXT the TXT records its `txtConflictMatchingMode` names (None, All or Prefix); NS everything at and
 *   below its name; CNAME everything at its name; and every record a CNAME at its name. CAA and TLSA records add up;
 * - SPFM adds its rules to the SPF record at its name, or starts one (SpfRecord);
 * - only records that were in the zone before are taken out, never one the template adds or asks for, and a record
 *   the zone already has is kept as it is;
 * - a TTL is a wish: the nearest TTL Northname offers is used, and a record joining a set that stays takes its TTL.
 *
 * The zone left behind must pass the rules a record typed by hand passes (RecordRules), or nothing is planned.
 *
 * @phpstan-type Entry array{record: RecordDraft, original: int|null, wanted: bool}
 */
final class TemplatePlanner
{
    /**
     * @param  list<RecordDraft>  $existing  The zone's records now; none for a zone hosted elsewhere
     * @param  array<string, string>  $values  Variable values by name
     * @param  list<string>|null  $groups  Domain Connect group IDs to apply; null applies every record
     * @param  list<string>  $forwarded  The zone's names with web forwarding (P61)
     *
     * @throws TemplateProblem When the template or a value can't be used, naming the form field when there is one
     * @throws ClientAreaProblem When a record it would make can't be published
     */
    public function plan(Template $template, string $zone, array $existing = [], string $host = '', array $values = [], ?array $groups = null, array $forwarded = []): TemplatePlan
    {
        $zone = strtolower(rtrim($zone, '.'));
        $host = $this->host($template, $zone, $host);
        $records = array_values(array_filter($template->records, fn (array $record): bool => $this->inGroups($record, $groups)));

        if ($records === []) {
            throw new TemplateProblem(__('None of the template’s records belong to the groups asked for.'));
        }

        $values = $this->values($template, $zone, $records, $values);
        $variables = ['domain' => $zone, 'host' => $host, 'fqdn' => $host === '' ? $zone : $host.'.'.$zone] + $values;

        /** @var array<int, Entry> $working */
        $working = [];

        foreach ($existing as $index => $record) {
            $working[] = ['record' => $record, 'original' => $index, 'wanted' => false];
        }

        foreach ($records as $record) {
            if ($this->leftOut($template, $record, $values)) {
                continue;
            }

            $type = is_string($record['type'] ?? null) ? strtoupper($record['type']) : '';

            if ($type === 'SPFM') {
                $owner = $this->owner($this->field($record, 'host', $variables, ''), $zone, $host);
                $this->mergeSpf($working, $zone, $owner, $this->field($record, 'spfRules', $variables));

                continue;
            }

            $recordType = DnsRecordType::tryFrom($type);

            if ($recordType === null) {
                throw new TemplateProblem(__('The template has :type records, which :brand DNS doesn’t publish.', ['type' => $type]));
            }

            $draft = $this->draft($recordType, $record, $zone, $host, $variables);
            $this->removeConflicts($working, $draft, $record, $variables);
            $this->add($working, $draft);
        }

        return $this->result($template, $zone, $host, $values, $existing, $working, $forwarded);
    }

    /**
     * The name below the domain the template is applied to, relative to the zone; "" for the domain itself.
     *
     * @throws TemplateProblem
     */
    private function host(Template $template, string $zone, string $host): string
    {
        $host = trim($host);

        try {
            $relative = $host === '' ? '@' : RecordInput::owner($host, $zone);
        } catch (ClientAreaProblem $problem) {
            throw new TemplateProblem($problem->getMessage(), 'host');
        }

        if ($relative === '@') {
            if ($template->hostRequired) {
                throw new TemplateProblem(__(':service goes on a name below the domain, such as www or blog. Write that name.', ['service' => $template->serviceName]), 'host');
            }

            return '';
        }

        if (str_contains($relative, '*')) {
            throw new TemplateProblem(__('Write the name without *.'), 'host');
        }

        return $relative;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>|null  $groups
     */
    private function inGroups(array $record, ?array $groups): bool
    {
        return $groups === null || in_array(is_string($record['groupId'] ?? null) ? $record['groupId'] : '', $groups, true);
    }

    /**
     * The values of the variables the records use. A built-in template's are cleaned and checked by kind; a Domain
     * Connect template's come from the service and are used exactly as sent.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, string>  $given
     * @return array<string, string>
     *
     * @throws TemplateProblem
     */
    private function values(Template $template, string $zone, array $records, array $given): array
    {
        $names = [];

        foreach ($records as $record) {
            foreach (Template::variablesIn($record) as $name) {
                $names[$name] = true;
            }
        }

        $values = [];

        foreach (array_keys($names) as $name) {
            $name = (string) $name;

            if ($template->source !== Template::BUILT_IN) {
                if (! array_key_exists($name, $given)) {
                    throw new TemplateProblem(__('The link from :service has no value for :name, which the template needs. Start again at :service.', ['service' => $template->serviceName, 'name' => $name]));
                }

                $values[$name] = $given[$name];

                continue;
            }

            $variable = $template->variables[$name] ?? new TemplateVariable($name, 'record_value');
            $value = $variable->clean($given[$name] ?? '');

            if ($value === '' && $variable->default !== null) {
                $value = $variable->default;
            }

            if ($value === '' && ! $variable->optional) {
                throw new TemplateProblem(__('Fill in :field.', ['field' => TemplateTexts::label($template, $variable)]), $name);
            }

            $values[$name] = $value === '' ? '' : $this->checked($template, $variable, $value, $zone);
        }

        return $values;
    }

    /**
     * A built-in variable's value, tidied the way people tend to paste it and checked by its kind, so a mistake is
     * shown next to the field it was made in.
     *
     * @throws TemplateProblem
     */
    private function checked(Template $template, TemplateVariable $variable, string $value, string $zone): string
    {
        $field = TemplateTexts::label($template, $variable);

        if ($variable->options !== [] && ! in_array($value, $variable->options, true)) {
            throw new TemplateProblem(__('Choose one of the options for :field.', ['field' => $field]), $variable->name);
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new TemplateProblem(__('The value can’t contain line breaks or other control characters.'), $variable->name);
        }

        return match ($variable->kind) {
            'verification_name', 'record_name', 'dkim_selector' => $this->relativeName($variable, $value, $zone),
            'target', 'verification_target', 'dkim_target', 'mx', 'policy_host', 'spf_include', 'ca' => $this->hostName($variable, $value, $field),
            'site' => $this->siteName($template, $variable, $value),
            'ip' => $this->address($variable, $value, FILTER_FLAG_IPV4, __(':value is not an IPv4 address, such as 192.0.2.1.', ['value' => $value])),
            'ipv6' => $this->address($variable, $value, FILTER_FLAG_IPV6, __(':value is not an IPv6 address, such as 2001:db8::1.', ['value' => $value])),
            'dkim' => $this->dkim($template, $variable, $value),
            'spf_rules' => $this->spfRules($variable, $value),
            'report_email' => $this->email($variable, $value),
            'logo_url' => $this->logoUrl($variable, $value),
            'policy_id' => $this->policyId($variable, $value),
            'did' => $this->did($variable, $value),
            default => $value,
        };
    }

    /**
     * A record name typed in full or with the parts the template adds itself ("google._domainkey" for a selector).
     *
     * @throws TemplateProblem
     */
    private function relativeName(TemplateVariable $variable, string $value, string $zone): string
    {
        $name = strtolower(rtrim($value, '.'));

        if (str_ends_with($name, '.'.$zone)) {
            $name = substr($name, 0, -strlen('.'.$zone));
        }

        if ($variable->kind === 'dkim_selector' && str_ends_with($name, '._domainkey')) {
            $name = substr($name, 0, -strlen('._domainkey'));
        }

        if (preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $name) !== 1) {
            throw new TemplateProblem(__('Write the name with letters, digits, hyphens, underscores and dots only.'), $variable->name);
        }

        return $name;
    }

    /**
     * A host name, also when pasted as an address or with the prefix SPF puts before it.
     *
     * @throws TemplateProblem
     */
    private function hostName(TemplateVariable $variable, string $value, string $field): string
    {
        $name = strtolower((string) preg_replace('~^(https?://|include:)~i', '', $value));
        $name = rtrim(explode('/', $name)[0], '.');

        if (preg_match('/^([a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $name) !== 1) {
            throw new TemplateProblem(__(':field must be a host name, such as :example.', [
                'field' => $field,
                'example' => $variable->example ?? 'host.example.net',
            ]), $variable->name);
        }

        return $name;
    }

    /**
     * The name of a site at the service, also when pasted as its whole address ("my-site.netlify.app").
     *
     * @throws TemplateProblem
     */
    private function siteName(Template $template, TemplateVariable $variable, string $value): string
    {
        $name = strtolower((string) preg_replace('~^https?://~i', '', $value));
        $name = rtrim(explode('/', $name)[0], '.');

        foreach ($template->records as $record) {
            foreach ($record as $field) {
                if (is_string($field) && preg_match('/%'.preg_quote($variable->name, '/').'%(\.[a-z0-9.-]+)/i', $field, $match) === 1
                    && str_ends_with($name, strtolower($match[1]))) {
                    $name = substr($name, 0, -strlen($match[1]));
                }
            }
        }

        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $name) !== 1) {
            throw new TemplateProblem(__('Write only the name of your site or app, such as :example.', ['example' => $variable->example ?? 'my-site']), $variable->name);
        }

        return $name;
    }

    /**
     * @throws TemplateProblem
     */
    private function address(TemplateVariable $variable, string $value, int $family, string $message): string
    {
        if (filter_var($value, FILTER_VALIDATE_IP, $family) === false) {
            throw new TemplateProblem($message, $variable->name);
        }

        return $value;
    }

    /**
     * @throws TemplateProblem
     */
    private function dkim(Template $template, TemplateVariable $variable, string $value): string
    {
        if (preg_match('/(^|;)\s*p=/', $value) !== 1) {
            throw new TemplateProblem(__('Paste the whole DKIM value from :service, with p= and the key.', ['service' => $template->serviceName]), $variable->name);
        }

        return $value;
    }

    /**
     * @throws TemplateProblem
     */
    private function spfRules(TemplateVariable $variable, string $value): string
    {
        $terms = array_values(array_filter(preg_split('/\s+/', $value) ?: [], fn (string $term): bool => $term !== '' && strtolower($term) !== 'v=spf1'));

        foreach ($terms as $term) {
            if (! SpfRecord::isMechanism($term)) {
                throw new TemplateProblem(__(':term is not an SPF mechanism. Write mechanisms such as include:_spf.example.com or ip4:192.0.2.1, separated by spaces.', ['term' => $term]), $variable->name);
            }
        }

        if ($terms === []) {
            throw new TemplateProblem(__('Write at least one mechanism, such as include:_spf.example.com.'), $variable->name);
        }

        return implode(' ', $terms);
    }

    /**
     * @throws TemplateProblem
     */
    private function email(TemplateVariable $variable, string $value): string
    {
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false || preg_match('/[,;!\s]/', $value) === 1) {
            throw new TemplateProblem(__('Write an email address, such as :example.', ['example' => $variable->example ?? 'reports@example.com']), $variable->name);
        }

        return $value;
    }

    /**
     * @throws TemplateProblem
     */
    private function logoUrl(TemplateVariable $variable, string $value): string
    {
        if (filter_var($value, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($value), 'https://') || preg_match('/[;,\s]/', $value) === 1) {
            throw new TemplateProblem(__('Write the logo’s address, starting with https://.'), $variable->name);
        }

        return $value;
    }

    /**
     * @throws TemplateProblem
     */
    private function policyId(TemplateVariable $variable, string $value): string
    {
        if (preg_match('/^[A-Za-z0-9]{1,32}$/', $value) !== 1) {
            throw new TemplateProblem(__('The policy ID is 1 to 32 letters and digits.'), $variable->name);
        }

        return $value;
    }

    /**
     * @throws TemplateProblem
     */
    private function did(TemplateVariable $variable, string $value): string
    {
        if (preg_match('/^did:(plc|web):[A-Za-z0-9._:%-]+$/', $value) !== 1) {
            throw new TemplateProblem(__('Write the DID, which starts with did:plc: or did:web:.'), $variable->name);
        }

        return $value;
    }

    /**
     * Whether the record is left out because it uses an optional variable left empty.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $values
     */
    private function leftOut(Template $template, array $record, array $values): bool
    {
        if ($template->source !== Template::BUILT_IN) {
            return false;
        }

        foreach (Template::variablesIn($record) as $name) {
            if (($template->variables[$name] ?? null)?->optional === true && ($values[$name] ?? '') === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * One record of the template as it will be published.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $variables
     *
     * @throws ClientAreaProblem
     */
    private function draft(DnsRecordType $type, array $record, string $zone, string $host, array $variables): RecordDraft
    {
        $fqdn = $variables['fqdn'];
        $ttl = $this->ttl($record, $variables);

        if ($type === DnsRecordType::SRV) {
            $base = $this->owner($this->field($record, 'name', $variables, ''), $zone, $host);
            $owner = $this->underscored($this->field($record, 'service', $variables)).'.'
                .$this->underscored($this->field($record, 'protocol', $variables))
                .($base === '@' ? '' : '.'.$base);
            $value = implode(' ', [
                $this->number($record, 'priority', $variables),
                $this->number($record, 'weight', $variables),
                $this->number($record, 'port', $variables),
                $this->pointsTo($this->field($record, 'target', $variables), $fqdn),
            ]);
        } else {
            $owner = $this->owner($this->field($record, 'host', $variables, ''), $zone, $host);
            $value = match ($type) {
                DnsRecordType::A, DnsRecordType::AAAA => $this->field($record, 'pointsTo', $variables),
                DnsRecordType::CNAME, DnsRecordType::NS => $this->pointsTo($this->field($record, 'pointsTo', $variables), $fqdn),
                DnsRecordType::MX => $this->number($record, 'priority', $variables).' '.$this->pointsTo($this->field($record, 'pointsTo', $variables), $fqdn),
                default => $this->field($record, 'data', $variables),
            };
        }

        return RecordInput::parse($zone, $this->absolute($owner, $zone), $type, $value, $ttl);
    }

    /**
     * A record's name relative to the zone: `host` (or an SRV record's `name`) is relative to the name the template
     * is applied to, unless it ends in a dot.
     *
     * @throws ClientAreaProblem
     */
    private function owner(string $field, string $zone, string $host): string
    {
        $field = trim($field);

        if (str_ends_with($field, '.')) {
            $name = strtolower(rtrim($field, '.'));

            if ($name !== $zone && ! str_ends_with($name, '.'.$zone)) {
                throw new TemplateProblem(__('The template has a record outside :domain.', ['domain' => LocaleFormat::domain($zone)]));
            }

            return RecordInput::owner($name.'.', $zone);
        }

        $relative = $field === '' || $field === '@' ? $host : ($host === '' ? $field : $field.'.'.$host);

        return $relative === '' ? '@' : RecordInput::owner($relative.'.'.$zone.'.', $zone);
    }

    private function absolute(string $owner, string $zone): string
    {
        return RecordText::fullName($owner, $zone).'.';
    }

    /**
     * "@" or nothing in `pointsTo` or `target` is the name the template is applied to.
     */
    private function pointsTo(string $value, string $fqdn): string
    {
        $value = trim($value);

        return $value === '' || $value === '@' ? $fqdn : $value;
    }

    /**
     * @throws TemplateProblem
     */
    private function underscored(string $label): string
    {
        $label = trim($label);

        if ($label === '') {
            throw new TemplateProblem(__('An SRV record of the template has no service or protocol.'));
        }

        return str_starts_with($label, '_') ? $label : '_'.$label;
    }

    /**
     * A field of a record with its variables filled in; $default when the record doesn't have it.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $variables
     *
     * @throws TemplateProblem
     */
    private function field(array $record, string $field, array $variables, ?string $default = null): string
    {
        $value = $record[$field] ?? null;

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            return $this->substitute($value, $variables);
        }

        if ($default !== null) {
            return $default;
        }

        throw new TemplateProblem(__('A :type record of the template has no :field.', [
            'type' => is_string($record['type'] ?? null) ? strtoupper($record['type']) : '?',
            'field' => $field,
        ]));
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $variables
     *
     * @throws TemplateProblem
     */
    private function number(array $record, string $field, array $variables): string
    {
        $value = trim($this->field($record, $field, $variables));

        if (preg_match('/^\d{1,5}$/', $value) !== 1) {
            throw new TemplateProblem(__('The :field of a record in the template is not a number.', ['field' => $field]));
        }

        return $value;
    }

    /**
     * The TTL Northname offers nearest to the one the record asks for; the default TTL when it asks for none.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $variables
     */
    private function ttl(array $record, array $variables): int
    {
        $value = $record['ttl'] ?? null;
        $text = is_int($value) ? (string) $value : (is_string($value) ? trim($this->substitute($value, $variables)) : '');

        return RecordInput::nearestTtl(ctype_digit($text) ? (int) $text : config()->integer('northname.dns.default_ttl'));
    }

    /**
     * @param  array<string, string>  $variables
     *
     * @throws TemplateProblem
     */
    private function substitute(string $text, array $variables): string
    {
        return (string) preg_replace_callback(Template::VARIABLE, function (array $match) use ($variables): string {
            if (! array_key_exists($match[1], $variables)) {
                throw new TemplateProblem(__('The template uses the variable :name, which has no value.', ['name' => $match[1]]));
            }

            return $variables[$match[1]];
        }, $text);
    }

    /**
     * Takes out the records in the zone that $draft can't live with.
     *
     * @param  array<int, Entry>  $working
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $variables
     */
    private function removeConflicts(array &$working, RecordDraft $draft, array $record, array $variables): void
    {
        $mode = is_string($record['txtConflictMatchingMode'] ?? null) ? $record['txtConflictMatchingMode'] : 'None';
        $prefix = $mode === 'Prefix' ? $this->field($record, 'txtConflictMatchingPrefix', $variables, '') : '';

        foreach ($working as $key => $entry) {
            if ($entry['original'] !== null && ! $entry['wanted'] && $this->conflicts($draft, $entry['record'], $mode, $prefix)) {
                unset($working[$key]);
            }
        }
    }

    private function conflicts(RecordDraft $new, RecordDraft $old, string $mode, string $prefix): bool
    {
        if ($new->type === DnsRecordType::NS) {
            return $old->name === $new->name || str_ends_with($old->name, '.'.$new->name);
        }

        if ($old->name !== $new->name) {
            return false;
        }

        if ($new->type === DnsRecordType::CNAME || $old->type === DnsRecordType::CNAME) {
            return true;
        }

        return match ($new->type) {
            DnsRecordType::A, DnsRecordType::AAAA => in_array($old->type, [DnsRecordType::A, DnsRecordType::AAAA], true),
            DnsRecordType::MX, DnsRecordType::SRV => $old->type === $new->type,
            DnsRecordType::TXT => $old->type === DnsRecordType::TXT && match ($mode) {
                'All' => true,
                'Prefix' => $prefix !== '' && str_starts_with(RecordText::decodeTxt($old->content), $prefix),
                default => false,
            },
            default => false,
        };
    }

    /**
     * Adds a record, or marks the identical one already there as wanted, so no later record of the template takes it
     * out.
     *
     * @param  array<int, Entry>  $working
     */
    private function add(array &$working, RecordDraft $draft): void
    {
        foreach ($working as $key => $entry) {
            if ($entry['record']->sameAs($draft)) {
                $working[$key]['wanted'] = true;

                return;
            }
        }

        $working[] = ['record' => $draft, 'original' => null, 'wanted' => true];
    }

    /**
     * Domain Connect's SPFM: the rules join the SPF record at the name, or start one. A TXT record can't sit beside
     * a CNAME record, so a CNAME there goes, as it would for TXT.
     *
     * @param  array<int, Entry>  $working
     *
     * @throws ClientAreaProblem
     */
    private function mergeSpf(array &$working, string $zone, string $owner, string $rules): void
    {
        $current = null;
        $ttl = config()->integer('northname.dns.default_ttl');

        foreach ($working as $key => $entry) {
            $record = $entry['record'];

            if ($record->name !== $owner) {
                continue;
            }

            if ($record->type === DnsRecordType::CNAME && $entry['original'] !== null && ! $entry['wanted']) {
                unset($working[$key]);
            } elseif ($record->type === DnsRecordType::TXT && RecordRules::isSpf($record->content)) {
                $text = RecordText::decodeTxt($record->content);

                // Two SPF records make every SPF check fail: the second one's senders join the first.
                if ($current === null) {
                    $current = $text;
                    $ttl = $record->ttl;
                } else {
                    $rules = $text.' '.$rules;
                }

                unset($working[$key]);
            }
        }

        $this->add($working, RecordInput::parse($zone, $this->absolute($owner, $zone), DnsRecordType::TXT, SpfRecord::merge($current, $rules), $ttl));
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<RecordDraft>  $existing
     * @param  array<int, Entry>  $working
     * @param  list<string>  $forwarded
     *
     * @throws ClientAreaProblem
     */
    private function result(Template $template, string $zone, string $host, array $values, array $existing, array $working, array $forwarded): TemplatePlan
    {
        $removed = $existing;

        foreach ($working as $entry) {
            if ($entry['original'] !== null) {
                unset($removed[$entry['original']]);
            }
        }

        // A record taken out and asked for again is simply kept, with its TTL.
        foreach ($working as $key => $entry) {
            if ($entry['original'] !== null) {
                continue;
            }

            foreach ($removed as $index => $old) {
                if ($old->sameAs($entry['record'])) {
                    $working[$key] = ['record' => $old, 'original' => $index, 'wanted' => true];
                    unset($removed[$index]);

                    break;
                }
            }
        }

        $working = $this->sharedTtls($working);
        $final = array_map(fn (array $entry): RecordDraft => $entry['record'], $working);
        $adds = [];
        $unchanged = [];

        foreach ($working as $key => $entry) {
            if ($entry['original'] === null) {
                $others = $final;
                unset($others[$key]);
                RecordRules::assertFits(array_values($others), $entry['record'], $zone, $forwarded);
                $adds[] = $entry['record'];
            } elseif ($entry['wanted']) {
                $unchanged[] = $entry['record'];
            }
        }

        if (count($final) > count($existing)) {
            RecordRules::assertRoom(count($final));
        }

        return new TemplatePlan($template, $zone, $host, $values, $adds, array_values($removed), $unchanged);
    }

    /**
     * DNS gives the records of one name and type a single TTL: new records take the TTL of the ones that stay, or
     * else the shortest the template asks for among them.
     *
     * @param  array<int, Entry>  $working
     * @return array<int, Entry>
     */
    private function sharedTtls(array $working): array
    {
        $staying = [];
        $shortest = [];

        foreach ($working as $entry) {
            $set = $entry['record']->name.' '.$entry['record']->type->value;

            if ($entry['original'] !== null) {
                $staying[$set] ??= $entry['record']->ttl;
            } else {
                $shortest[$set] = min($shortest[$set] ?? PHP_INT_MAX, $entry['record']->ttl);
            }
        }

        foreach ($working as $key => $entry) {
            $record = $entry['record'];
            $set = $record->name.' '.$record->type->value;
            $ttl = $staying[$set] ?? $shortest[$set] ?? $record->ttl;

            if ($entry['original'] === null && $ttl !== $record->ttl) {
                $working[$key]['record'] = new RecordDraft($record->name, $record->type, $ttl, $record->content);
            }
        }

        return $working;
    }
}
