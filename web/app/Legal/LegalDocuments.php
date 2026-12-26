<?php

namespace App\Legal;

use App\Support\Brand;
use App\Support\Localization\Locales;
use App\Support\Text\MarkdownFile;
use LogicException;

/**
 * Northname's own legal texts (P50): the terms, refunds and the right of withdrawal, the privacy policy, cookies and the
 * abuse policy. Each is a Markdown file per language in resources/legal/{locale} (App\Support\Text\MarkdownFile says how
 * they are written). Their facts come from LegalFacts (`:seller_name`, `:answer_time`…), and two tables are drawn from
 * the app itself: `[[retention]]` and `[[cookies]]`.
 *
 * Customers accept the version in the file's head (App\Checkout\Agreements). A changed text needs a new version:
 * resources/legal/versions.json holds a seal of each, and LegalPagesTest fails until both match.
 */
final class LegalDocuments
{
    /** Name of the text => the route that shows it. */
    public const ROUTES = [
        'terms' => 'legal.terms',
        'refunds' => 'legal.refunds',
        'privacy' => 'legal.privacy',
        'cookies' => 'legal.cookies',
        'abuse-policy' => 'legal.abuse',
    ];

    /** Block => the view that draws it. */
    private const BLOCKS = [
        '[[retention]]' => 'storefront.partials.retention',
        '[[cookies]]' => 'storefront.partials.cookies',
    ];

    /** @var array<string, array{title: string, summary: string, version: string, body: string}> */
    private array $sources = [];

    public function __construct(private readonly LegalFacts $facts) {}

    public function get(string $name, ?string $locale = null): LegalDocument
    {
        $locale = Locales::supportedOrNull($locale ?? app()->getLocale()) ?? Locales::default();
        $source = $this->source($name, $locale);
        $previous = app()->getLocale();

        // The facts, the tables and the links are all in the text's own language.
        Locales::apply($locale);

        try {
            $html = MarkdownFile::html($source['body'], $this->facts->all(), self::BLOCKS);
        } finally {
            Locales::apply($previous);
        }

        return new LegalDocument($name, $locale, Brand::inText($source['title'], $locale), Brand::inText($source['summary'], $locale), $source['version'], $html, MarkdownFile::sections($html));
    }

    /**
     * The version customers accept: the date the text took effect.
     */
    public function version(string $name): string
    {
        return $this->source($name, Locales::default())['version'];
    }

    /**
     * Whether a lawyer has checked the texts. Until then every page says it is a draft.
     */
    public static function reviewed(): bool
    {
        return config()->boolean('northname.legal.reviewed');
    }

    public static function path(string $name, string $locale): string
    {
        return resource_path("legal/{$locale}/{$name}.md");
    }

    /**
     * @return array{title: string, summary: string, version: string, body: string}
     */
    private function source(string $name, string $locale): array
    {
        if (! array_key_exists($name, self::ROUTES)) {
            throw new LogicException("There is no legal text called {$name}.");
        }

        return $this->sources["{$locale}/{$name}"] ??= self::read(self::path($name, $locale));
    }

    /**
     * @return array{title: string, summary: string, version: string, body: string}
     */
    private static function read(string $path): array
    {
        ['head' => $head, 'body' => $body] = MarkdownFile::read($path);

        return [
            'title' => $head['title'] ?? throw new LogicException("{$path} has no title."),
            'summary' => $head['summary'] ?? throw new LogicException("{$path} has no summary."),
            'version' => $head['version'] ?? throw new LogicException("{$path} has no version."),
            'body' => $body,
        ];
    }
}
