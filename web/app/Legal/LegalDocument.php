<?php

namespace App\Legal;

/**
 * One of Northname's legal texts in one language, ready to show (App\Legal\LegalDocuments).
 */
final readonly class LegalDocument
{
    /**
     * @param  array<string, string>  $sections  Id => heading of each section, for the list at the top of the page
     */
    public function __construct(
        public string $name,
        public string $locale,
        public string $title,
        public string $summary,
        public string $version,
        public string $html,
        public array $sections,
    ) {}
}
