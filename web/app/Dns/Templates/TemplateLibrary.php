<?php

namespace App\Dns\Templates;

use App\Enums\DnsTemplateCategory;
use App\Support\Brand;
use Illuminate\Support\Facades\File;
use JsonException;

/**
 * The built-in DNS templates (P63): one JSON file per service in `resources/dns-templates`, curated in the repository
 * and checked against `schema.json` and the Domain Connect schema in CI. They are read once per process.
 */
class TemplateLibrary
{
    /** @var array<string, Template>|null Keyed by service ID, in name order */
    private ?array $templates = null;

    /**
     * @return array<string, Template>
     */
    public function all(): array
    {
        if ($this->templates !== null) {
            return $this->templates;
        }

        $templates = [];

        foreach (File::files(self::directory()) as $file) {
            if ($file->getExtension() !== 'json' || $file->getFilename() === 'schema.json') {
                continue;
            }

            try {
                $data = json_decode((string) file_get_contents($file->getPathname()), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (is_array($data)) {
                // Domain Connect names a provider in every template. For the built-in ones it is the shop itself (P75).
                $template = Template::fromArray(['providerId' => Brand::domain(), 'providerName' => Brand::name()] + $data, Template::BUILT_IN);
                $templates[$template->serviceId] = $template;
            }
        }

        uasort($templates, fn (Template $a, Template $b): int => strcasecmp($a->serviceName, $b->serviceName));

        return $this->templates = $templates;
    }

    public function find(string $serviceId): ?Template
    {
        return $this->all()[$serviceId] ?? null;
    }

    /**
     * The templates of one category, in name order.
     *
     * @return list<Template>
     */
    public function inCategory(DnsTemplateCategory $category): array
    {
        return array_values(array_filter($this->all(), fn (Template $template): bool => $template->category === $category));
    }

    public static function directory(): string
    {
        return resource_path('dns-templates');
    }
}
