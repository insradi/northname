<?php

namespace App\Notices;

use App\Enums\CustomerNoticeKind;
use App\Support\Localization\Locales;
use App\Support\Text\MarkdownFile;

/**
 * What is usually said (P56, resources/notices/{locale}/{kind}.md): a text for each kind of notice, so that on a bad day nobody
 * starts from an empty page. What only a person knows stands between two curly brackets, `{{what changes}}`, and a notice can't
 * leave before each of them has been filled in or taken out.
 */
final class UsualTexts
{
    /**
     * Language => subject and body; empty when there is no usual text for it.
     *
     * @return array<string, array{subject: string, body: string}>
     */
    public static function of(CustomerNoticeKind $kind): array
    {
        $texts = [];

        foreach ($kind->hasUsualText() ? Locales::codes() : [] as $locale) {
            $path = self::path($kind, $locale);

            // A shop with a language of its own writes this one itself.
            if (is_file($path)) {
                ['head' => $head, 'body' => $body] = MarkdownFile::read($path);
                $texts[$locale] = ['subject' => $head['title'] ?? '', 'body' => $body];
            }
        }

        return $texts;
    }

    /**
     * What still waits for a person, as it stands in the text.
     *
     * @return list<string>
     */
    public static function unfilled(string $text): array
    {
        preg_match_all('/\{\{.*?\}\}/su', $text, $found);

        return $found[0];
    }

    public static function path(CustomerNoticeKind $kind, string $locale): string
    {
        return resource_path("notices/{$locale}/{$kind->value}.md");
    }
}
