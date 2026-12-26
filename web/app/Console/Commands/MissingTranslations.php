<?php

namespace App\Console\Commands;

use App\Support\Localization\Locales;
use App\Support\Localization\TranslationAudit;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Lists what customers would still read in English (P73): for whoever adds a text, and for whoever adds a language. The tests
 * hold a version to the same list.
 */
class MissingTranslations extends Command
{
    protected $signature = 'translations:missing {locale? : Only this language, as in fi}';

    protected $description = 'List the texts for customers that have no translation yet';

    public function handle(TranslationAudit $audit): int
    {
        $only = $this->argument('locale');
        $missing = $audit->missing();

        if (is_string($only) && ! array_key_exists($only, $missing)) {
            $this->components->error("{$only} isn’t one of the languages to translate into: ".implode(', ', array_keys($missing)).'. They are in config/northname.php.');

            return self::INVALID;
        }

        foreach (is_string($only) ? [$only => $missing[$only]] : $missing as $locale => $texts) {
            $this->line(sprintf('%s: %s', Locales::englishName($locale), $texts === [] ? 'nothing is missing.' : count($texts).' missing.'));

            foreach ($texts as $text) {
                // One line for each, however many the text itself has, as it stands in the JSON file.
                $this->line('  '.OutputFormatter::escape((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
            }
        }

        return self::SUCCESS;
    }
}
