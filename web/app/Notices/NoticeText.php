<?php

namespace App\Notices;

use App\Models\CustomerNotice;
use App\Support\Brand;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use App\Support\Text\MarkdownFile;
use Illuminate\Support\HtmlString;

/**
 * What a notice says in one language (P56). Staff write it like the shop's other long texts (App\Support\Text\MarkdownFile):
 * `:brand` is the shop's name, `:date` the day it takes effect, in the reader's language, and `[terms](route:legal.terms)` a page
 * of ours.
 */
final readonly class NoticeText
{
    private function __construct(
        public string $locale,
        public string $subject,
        public string $body,
        private string $day,
    ) {}

    public static function of(CustomerNotice $notice, string $locale): self
    {
        // A language the shop has taken on since the notice was sent.
        $locale = isset($notice->texts[$locale]) ? $locale : Locales::default();
        $day = $notice->takes_effect_on === null ? '' : LocaleFormat::date($notice->takes_effect_on, $locale);
        $subject = trim((string) ($notice->texts[$locale]['subject'] ?? ''));

        return new self(
            $locale,
            strtr(Brand::inText($subject, $locale), [':date' => $day]),
            trim((string) ($notice->texts[$locale]['body'] ?? '')),
            $day,
        );
    }

    /**
     * For a page of ours.
     */
    public function html(): HtmlString
    {
        return $this->inItsLanguage(fn (): HtmlString => new HtmlString(MarkdownFile::html($this->body, ['date' => $this->day])));
    }

    /**
     * For the email.
     */
    public function markdown(): HtmlString
    {
        return $this->inItsLanguage(fn (): HtmlString => MarkdownFile::forEmail($this->body, ['date' => $this->day]));
    }

    /**
     * Links lead to the pages in this language, and a queue worker has none of its own.
     *
     * @param  callable(): HtmlString  $make
     */
    private function inItsLanguage(callable $make): HtmlString
    {
        $before = app()->getLocale();
        Locales::apply($this->locale);

        try {
            return $make();
        } finally {
            Locales::apply($before);
        }
    }
}
