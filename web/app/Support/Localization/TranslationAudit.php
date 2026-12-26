<?php

namespace App\Support\Localization;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Finds customer-facing texts without a translation (P12). Run by tests/Feature/Localization/TranslationsTest.php, so
 * a missing Finnish or Swedish text fails CI.
 *
 * Scanned: our customer-facing code plus the Fortify and framework texts customers see (auth errors, password rules,
 * verification and reset emails). The admin panel is English only and not scanned.
 */
final class TranslationAudit
{
    public const SCAN_PATHS = [
        'resources/views',
        'app/Actions',
        'app/Api',
        'app/Billing',
        'app/Checkout',
        'app/ClientArea',
        'app/Dns',
        'app/Forwarding',
        'app/Guides',
        'app/Health',
        'app/Helpdesk',
        'app/Http',
        'app/Invitations',
        'app/Legal',
        'app/Livewire',
        'app/MailForwarding',
        'app/NameWatch',
        'app/Notices',
        'app/Orders',
        'app/Storefront',
        'app/Notifications',
        'app/Payments',
        'app/Portfolio',
        'app/Privacy',
        'app/Promotions',
        'app/Security',
        'app/Support',
        'app/Tools',
        'app/Whois',
        'app/Enums/AccountRole.php',
        'app/Enums/ApiScope.php',
        'app/Enums/WebhookEventType.php',
        'bootstrap/app.php',
        'routes/web.php',
        'vendor/laravel/fortify/src',
        'vendor/laravel/framework/src/Illuminate/Auth/Notifications',
        'vendor/laravel/framework/src/Illuminate/Notifications/resources/views',
        'vendor/laravel/framework/src/Illuminate/Mail/resources/views',
    ];

    /** Keys built by string concatenation, which the scanner can't read. */
    public const EXTRA_KEYS = [
        "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:",
    ];

    /** Framework translation files, compared key by key with Laravel's English originals. */
    public const GROUPS = ['auth', 'pagination', 'passwords', 'validation'];

    private const CALL = '/(?:__|trans|trans_choice|Lang::get|@lang)\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")\s*[,)]/s';

    /**
     * Every literal text key used in the scanned code, sorted.
     *
     * @return list<string>
     */
    public function usedKeys(): array
    {
        $keys = [];

        foreach (self::SCAN_PATHS as $path) {
            foreach ($this->files(base_path($path)) as $file) {
                preg_match_all(self::CALL, (string) file_get_contents($file), $matches, PREG_SET_ORDER);

                foreach ($matches as $match) {
                    $keys[] = isset($match[2]) && $match[2] !== ''
                        ? stripcslashes($match[2])
                        : str_replace(["\\'", '\\\\'], ["'", '\\'], $match[1]);
                }
            }
        }

        $keys = array_values(array_unique(array_filter($keys, fn (string $key): bool => $key !== '')));
        sort($keys);

        return $keys;
    }

    /**
     * Missing translations per locale (every locale except English).
     *
     * @return array<string, list<string>>
     */
    public function missing(): array
    {
        $jsonKeys = $this->requiredJsonKeys();
        $missing = [];

        foreach ($this->translatedLocales() as $locale) {
            $json = $this->json($locale);
            $list = [];

            foreach ($jsonKeys as $key) {
                if (! is_string($json[$key] ?? null) || trim($json[$key]) === '') {
                    $list[] = $key;
                }
            }

            foreach (self::GROUPS as $group) {
                $translated = Arr::dot($this->group($locale, $group));

                foreach (Arr::dot($this->englishGroup($group)) as $key => $original) {
                    // Only real texts; e.g. validation.attributes is an empty list in English.
                    if (is_string($original) && ! array_key_exists($key, $translated)) {
                        $list[] = "{$group}.{$key}";
                    }
                }
            }

            $missing[$locale] = $list;
        }

        return $missing;
    }

    /**
     * Translations that lose a :placeholder of the original, per locale.
     *
     * @return array<string, list<string>>
     */
    public function placeholderProblems(): array
    {
        $problems = [];

        foreach ($this->translatedLocales() as $locale) {
            $list = [];

            foreach ($this->json($locale) as $key => $translation) {
                if (is_string($translation) && ! $this->keepsPlaceholders((string) $key, $translation)) {
                    $list[] = (string) $key;
                }
            }

            foreach (self::GROUPS as $group) {
                $english = Arr::dot($this->englishGroup($group));

                foreach (Arr::dot($this->group($locale, $group)) as $key => $translation) {
                    $original = $english[$key] ?? null;

                    if (is_string($original) && is_string($translation) && ! $this->keepsPlaceholders($original, $translation)) {
                        $list[] = "{$group}.{$key}";
                    }
                }
            }

            $problems[$locale] = $list;
        }

        return $problems;
    }

    /**
     * Customer-facing texts with the software's name or its author's domain written into them, by place. Another shop's
     * customers must never read them (P75).
     *
     * @return list<string>
     */
    public function named(): array
    {
        $found = [];

        foreach ($this->usedKeys() as $key) {
            if (stripos($key, 'northname') !== false) {
                $found[] = "code: {$key}";
            }
        }

        foreach ($this->translatedLocales() as $locale) {
            foreach ($this->json($locale) as $key => $text) {
                if (stripos($key.' '.(is_string($text) ? $text : ''), 'northname') !== false) {
                    $found[] = "lang/{$locale}.json: {$key}";
                }
            }
        }

        foreach ([resource_path('legal') => 'md', resource_path('views') => 'php'] as $directory => $extension) {
            foreach (File::allFiles($directory) as $file) {
                // The admin's own views speak of the software; staff read them, not customers.
                if ($file->getExtension() !== $extension || str_starts_with($file->getRelativePathname(), 'filament')) {
                    continue;
                }

                // Comments, configuration keys and names in the code aren't read by anyone.
                $text = (string) preg_replace(['/\{\{--.*?--\}\}/s', '#^\s*(//|\*|/\*).*$#m', '/[\'"]northname\.[a-z_.]+[\'"]/', '/[$\\\\]\w*Northname\w*/'], '', $file->getContents());

                if (stripos($text, 'northname') !== false) {
                    $found[] = $file->getRelativePathname();
                }
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function requiredJsonKeys(): array
    {
        $keys = [];

        foreach ([...$this->usedKeys(), ...self::EXTRA_KEYS, ...array_keys($this->json('en'))] as $key) {
            $key = (string) $key;

            // "validation.required" and the like live in the group files, which are checked separately.
            if (preg_match('/^('.implode('|', self::GROUPS).')\.[A-Za-z0-9_.-]+$/', $key) !== 1) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return list<string>
     */
    private function translatedLocales(): array
    {
        return array_values(array_filter(Locales::codes(), fn (string $code): bool => $code !== 'en'));
    }

    private function keepsPlaceholders(string $original, string $translation): bool
    {
        preg_match_all('/:([A-Za-z_]+)/', $original, $needed);

        foreach (array_unique($needed[1]) as $placeholder) {
            if (stripos($translation, ':'.$placeholder) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(string $locale): array
    {
        $path = lang_path("{$locale}.json");
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function group(string $locale, string $group): array
    {
        $path = lang_path("{$locale}/{$group}.php");
        $data = is_file($path) ? require $path : [];

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function englishGroup(string $group): array
    {
        $path = base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$group}.php");
        $data = is_file($path) ? require $path : [];

        return is_array($data) ? $data : [];
    }

    /**
     * @return list<string>
     */
    private function files(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }

        if (! is_dir($path)) {
            return [];
        }

        return array_values(array_map(
            fn (SplFileInfo $file): string => $file->getPathname(),
            array_filter(File::allFiles($path), fn (SplFileInfo $file): bool => $file->getExtension() === 'php'),
        ));
    }
}
