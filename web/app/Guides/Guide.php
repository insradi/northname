<?php

namespace App\Guides;

/**
 * One guide in one language, ready to show (App\Guides\Guides).
 */
final readonly class Guide
{
    /**
     * @param  array<string, string>  $sections  Id => heading of each section, for the list at the top of the page
     * @param  string|null  $who  About an ending: who can have one, where its registry has rules of its own (`who:` in the head)
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $summary,
        public string $html,
        public array $sections,
        public ?string $who = null,
    ) {}
}
