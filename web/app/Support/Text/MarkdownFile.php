<?php

namespace App\Support\Text;

use App\Support\Brand;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use LogicException;

/**
 * The long texts customers read, each a Markdown file per language: the legal texts (P50, App\Legal\LegalDocuments), the
 * guides (P70, App\Guides\Guides) and the usual texts of notices (P56, App\Notices\UsualTexts). Whoever checks or changes them
 * works on plain text. A file starts with a head (`title: …` and the like between two lines of `---`), and in a text:
 *
 * - `## Heading {#id}`: the id is the same in every language, so a link finds its section in all of them;
 * - `:some_fact`: something the app knows, so that a text can't say what the app doesn't do. A fact that doesn't apply
 *   here is empty, and takes its own paragraph or point with it;
 * - `[text](route:prices#reminders-heading)`: a page of ours, in the reader's language. What a route needs follows in
 *   brackets: `route:domains.ending(fi)`;
 * - `[[block]]`: something the app draws itself, such as a table.
 */
final class MarkdownFile
{
    /** A page of ours: the route, what it needs, and the place on the page. */
    private const ROUTE = 'route:([a-z.-]+)(?:\(([a-z0-9.-]+)\))?(#[a-z0-9-]+)?';

    /**
     * @return array{head: array<string, string>, body: string}
     */
    public static function read(string $path): array
    {
        if (preg_match('/\A---\n(.*?)\n---\n(.*)\z/s', (string) @file_get_contents($path), $parts) !== 1) {
            throw new LogicException("{$path} has no head.");
        }

        preg_match_all('/^([a-z]+): (.+)$/m', $parts[1], $lines);

        return ['head' => array_combine($lines[1], $lines[2]), 'body' => trim($parts[2])];
    }

    /**
     * The text as HTML, in the language the app speaks now.
     *
     * @param  array<string, string|Htmlable>  $facts  Name, without the colon => what it says
     * @param  array<string, string>  $blocks  `[[name]]` => the view that draws it
     */
    public static function html(string $body, array $facts = [], array $blocks = []): string
    {
        $html = Str::markdown(Brand::inText($body), ['html_input' => 'escape', 'allow_unsafe_links' => false]);
        $html = (string) preg_replace('/<h([23])>(.*?) \{#([a-z0-9-]+)\}<\/h\1>/su', '<h$1 id="$3">$2</h$1>', $html);
        $html = str_replace(['<table>', '</table>'], ['<div class="table-wrap"><table>', '</table></div>'], $html);
        $html = str_replace('<a href="https://', '<a rel="noopener" href="https://', $html);
        $html = (string) preg_replace_callback(
            '/href="'.self::ROUTE.'"/',
            fn (array $match): string => 'href="'.e(self::address($match[1], $match[2] ?? '').($match[3] ?? '')).'"',
            $html,
        );

        $filled = [];

        foreach ($facts as $name => $value) {
            $filled[':'.$name] = e($value);
        }

        // strtr takes the longest name first, so :renew_lead never eats the start of :renew_lead_ax.
        $html = strtr($html, $filled);
        // A paragraph or a point that is nothing but a fact goes when the fact is empty.
        $html = (string) preg_replace('~<(p|li)>\s*</\1>\n?~', '', $html);

        foreach ($blocks as $block => $view) {
            if (str_contains($html, $block)) {
                $html = str_replace("<p>{$block}</p>", View::make($view)->render(), $html);
            }
        }

        return $html;
    }

    /**
     * The same text for an email, which the mail layout makes from Markdown itself: links and facts filled in, and what looks like
     * HTML as text.
     *
     * @param  array<string, string>  $facts
     */
    public static function forEmail(string $body, array $facts = []): HtmlString
    {
        $text = (string) preg_replace_callback(
            '/\]\('.self::ROUTE.'\)/',
            fn (array $match): string => ']('.self::address($match[1], $match[2] ?? '').($match[3] ?? '').')',
            Brand::inText($body),
        );
        $filled = [];

        foreach ($facts as $name => $value) {
            $filled[':'.$name] = $value;
        }

        return new HtmlString(e(strtr($text, $filled), false));
    }

    /**
     * Id => heading of each section, for the list at the top of a page.
     *
     * @return array<string, string>
     */
    public static function sections(string $html): array
    {
        preg_match_all('/<h2 id="([a-z0-9-]+)">(.*?)<\/h2>/su', $html, $headings);

        return array_map(
            fn (string $heading): string => html_entity_decode(strip_tags($heading), ENT_QUOTES | ENT_HTML5),
            array_combine($headings[1], $headings[2]),
        );
    }

    /**
     * A route's one parameter beside the language, if it has one, goes by the name the route gives it.
     */
    private static function address(string $route, string $parameter): string
    {
        if ($parameter === '') {
            return route($route);
        }

        $names = app('router')->getRoutes()->getByName($route)?->parameterNames() ?? throw new LogicException("There is no route called {$route}.");

        return route($route, [array_values(array_diff($names, ['locale']))[0] ?? 0 => $parameter]);
    }
}
