<?php

namespace App\Dns\DomainConnect;

use App\Dns\Templates\Template;
use App\Enums\DomainConnectTemplateStatus;
use App\Models\DomainConnectTemplate;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use Throwable;

/**
 * Staff import Domain Connect templates one at a time (P63), after reading them: from Domain-Connect/Templates at a
 * fixed commit, so what was reviewed is what is stored, or pasted. Never fetched again, never followed live. The file
 * must pass the Domain Connect schema and use only what Northname DNS can publish; it is stored as it came, waiting
 * for approval. Importing a template again replaces it and asks for approval again.
 */
class TemplateImport
{
    /** Record types Northname DNS can publish; SPFM is merged into a TXT record. */
    public const SUPPORTED_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SPFM', 'SRV', 'NS', 'CAA', 'TLSA'];

    /**
     * @throws RuntimeException With a message for staff
     */
    public function import(?string $url, ?string $json, User $staff): DomainConnectTemplate
    {
        $url = $url === null ? '' : trim($url);

        if ($url !== '') {
            $json = $this->fetch($url);
        }

        if ($json === null || trim($json) === '') {
            throw new RuntimeException('Give the address of the file at a fixed commit, or paste the template.');
        }

        $template = $this->check($json);
        $sha256 = hash('sha256', $json);

        return DB::transaction(function () use ($template, $json, $sha256, $url, $staff): DomainConnectTemplate {
            $attributes = [
                'provider_id' => $template->providerId,
                'service_id' => $template->serviceId,
                'version' => $template->version,
                'template' => $json,
                'sha256' => $sha256,
                'source_url' => $url === '' ? null : $url,
                'status' => DomainConnectTemplateStatus::Pending,
                'imported_by' => $staff->id,
                'approved_by' => null,
                'approved_at' => null,
            ];

            $existing = DomainConnectTemplate::query()
                ->whereRaw('LOWER(provider_id) = ?', [strtolower($template->providerId)])
                ->whereRaw('LOWER(service_id) = ?', [strtolower($template->serviceId)])
                ->lockForUpdate()
                ->first();

            if ($existing instanceof DomainConnectTemplate) {
                $existing->update($attributes);
            } else {
                $existing = DomainConnectTemplate::create($attributes);
            }

            Audit::record('domain_connect.template_imported', $staff, [
                'template' => $template->key(),
                'version' => $template->version,
                'sha256' => $sha256,
                'source' => $url === '' ? 'pasted' : $url,
            ]);

            return $existing;
        });
    }

    public function approve(DomainConnectTemplate $record, User $staff): void
    {
        $record->update(['status' => DomainConnectTemplateStatus::Approved, 'approved_by' => $staff->id, 'approved_at' => now()]);

        Audit::record('domain_connect.template_approved', $staff, [
            'template' => $record->getAttribute('provider_id').'/'.$record->getAttribute('service_id'),
            'sha256' => $record->getAttribute('sha256'),
        ]);
    }

    public function disable(DomainConnectTemplate $record, User $staff): void
    {
        $record->update(['status' => DomainConnectTemplateStatus::Disabled]);

        Audit::record('domain_connect.template_disabled', $staff, [
            'template' => $record->getAttribute('provider_id').'/'.$record->getAttribute('service_id'),
        ]);
    }

    /**
     * The template, when it passes the Domain Connect schema and Northname can apply it.
     *
     * @throws RuntimeException
     */
    public function check(string $json): Template
    {
        if (strlen($json) > 200_000) {
            throw new RuntimeException('That is far too long for a template.');
        }

        try {
            $object = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $array = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('That is not valid JSON: '.$exception->getMessage());
        }

        $errors = self::schemaErrors($object, 'domain-connect/template.schema.json');

        if ($errors !== []) {
            throw new RuntimeException('It does not follow the Domain Connect template schema: '.implode('; ', array_slice($errors, 0, 5)));
        }

        try {
            $template = Template::fromArray(is_array($array) ? $array : [], Template::DOMAIN_CONNECT);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException($exception->getMessage());
        }

        if ($template->syncBlock) {
            throw new RuntimeException('The template can only be applied asynchronously (syncBlock), which Northname does not offer.');
        }

        foreach ($template->records as $record) {
            $type = is_string($record['type'] ?? null) ? strtoupper($record['type']) : '';

            if (! in_array($type, self::SUPPORTED_TYPES, true)) {
                throw new RuntimeException("It has {$type} records, which Northname DNS cannot publish.");
            }

            if (is_string($record['groupId'] ?? null) && str_contains($record['groupId'], '%')) {
                throw new RuntimeException('A groupId contains a variable, which Domain Connect does not allow.');
            }
        }

        if (strcasecmp($template->providerId, config()->string('northname.dns.domain_connect.provider_id')) === 0) {
            throw new RuntimeException('The provider ID is the shop’s own: built-in templates belong in resources/dns-templates.');
        }

        return $template;
    }

    /**
     * What is wrong with $data (decoded as objects) according to a schema in resources/, as "path: message" lines.
     *
     * @return list<string>
     */
    public static function schemaErrors(mixed $data, string $schema): array
    {
        $result = (new Validator)->validate($data, json_decode((string) file_get_contents(resource_path($schema)), false));
        $error = $result->error();

        if ($result->isValid() || $error === null) {
            return [];
        }

        $lines = [];

        foreach ((new ErrorFormatter)->format($error, false) as $path => $message) {
            $lines[] = ($path === '' ? '/' : $path).': '.(is_string($message) ? $message : (string) json_encode($message));
        }

        return $lines;
    }

    /**
     * @throws RuntimeException
     */
    private function fetch(string $url): string
    {
        $source = config()->string('northname.dns.domain_connect.template_source');

        if (preg_match('~^'.preg_quote($source, '~').'[0-9a-f]{40}/[A-Za-z0-9._-]+\.json$~', $url) !== 1) {
            throw new RuntimeException("Use the file's address at a fixed commit: {$source}<40-character commit>/<file>.json");
        }

        try {
            $response = Http::timeout(15)->withOptions(['allow_redirects' => false])->get($url);
        } catch (Throwable) {
            throw new RuntimeException('GitHub could not be reached. Try again, or paste the template.');
        }

        if (! $response->successful()) {
            throw new RuntimeException("GitHub answered {$response->status()} for that file.");
        }

        return $response->body();
    }
}
