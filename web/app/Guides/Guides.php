<?php

namespace App\Guides;

use App\Support\Brand;
use App\Support\Localization\Locales;
use App\Support\Text\MarkdownFile;
use LogicException;

/**
 * The guides (P70): how to move a domain here, how to set up email on one, and what is worth knowing about some endings.
 * Each is a Markdown file per language in resources/guides/{locale} (App\Support\Text\MarkdownFile says how they are
 * written); one about an ending is in `endings/`, named after it, and is shown on that ending's page
 * (App\Guides\EndingPages) while the shop sells it.
 *
 * A text never names a price: those are drawn from the catalogue each time the page is opened. What depends on how the
 * shop is set up comes from GuideFacts.
 */
final class Guides
{
    /** The guides that aren't about one ending, in the order they are listed. */
    public const GENERAL = ['transfer', 'email'];

    /** Block => the view that draws it. */
    private const BLOCKS = [
        '[[transfer-prices]]' => 'storefront.partials.transfer-prices',
        '[[mail-services]]' => 'storefront.partials.mail-services',
    ];

    public function __construct(private readonly GuideFacts $facts) {}

    /**
     * A guide in the language the app speaks now.
     */
    public function get(string $name): Guide
    {
        if (! in_array($name, self::GENERAL, true)) {
            throw new LogicException("There is no guide called {$name}.");
        }

        return $this->read($name);
    }

    /**
     * What is worth knowing about one ending, or null when nobody has written it.
     */
    public function ending(string $ending): ?Guide
    {
        return self::hasText($ending) ? $this->read('endings/'.$ending) : null;
    }

    public static function hasText(string $ending): bool
    {
        return preg_match('/^[a-z0-9-]+$/', $ending) === 1 && is_file(self::path('endings/'.$ending, Locales::default()));
    }

    /**
     * The endings somebody has written about, sold here or not.
     *
     * @return list<string>
     */
    public static function endings(): array
    {
        return array_map(fn (string $file): string => basename($file, '.md'), glob(self::path('endings/*', Locales::default())) ?: []);
    }

    public static function path(string $name, string $locale): string
    {
        return resource_path("guides/{$locale}/{$name}.md");
    }

    private function read(string $name): Guide
    {
        $path = self::path($name, Locales::supportedOrNull(app()->getLocale()) ?? Locales::default());
        ['head' => $head, 'body' => $body] = MarkdownFile::read($path);
        $html = MarkdownFile::html($body, $this->facts->all(), self::BLOCKS);

        return new Guide(
            $name,
            Brand::inText($head['title'] ?? throw new LogicException("{$path} has no title.")),
            Brand::inText($head['summary'] ?? throw new LogicException("{$path} has no summary.")),
            $html,
            MarkdownFile::sections($html),
            $head['who'] ?? null,
        );
    }
}
