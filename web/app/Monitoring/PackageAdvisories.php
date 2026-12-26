<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Whether somebody has published a security problem in the packages this release runs on (P56). Every push looks too
 * (ci-audit.sh, which infra/scripts/10 installs), but a problem is found whenever it is found, and the shop may not be pushed to for months.
 *
 * Composer asks Packagist, about the packages in composer.lock without those for development, and leaves out what
 * composer.json accepts with a reason (`config.audit.ignore`). JavaScript is made on push, by packages that never run here.
 */
final class PackageAdvisories
{
    private const KEY = 'monitoring:package-advisories';

    /**
     * Asks now, and remembers the answer. What was known stays known when there is none.
     *
     * @return string|null Why there was no answer
     */
    public function look(): ?string
    {
        $home = storage_path('framework/composer');
        File::ensureDirectoryExists($home);
        $answer = Process::path(base_path())
            ->env(['COMPOSER_HOME' => $home])
            ->timeout(90)
            ->run(['composer', 'audit', '--locked', '--no-dev', '--abandoned=ignore', '--format=json', '--no-interaction']);
        $said = json_decode($answer->output(), true);

        if (! is_array($said) || ! is_array($said['advisories'] ?? null)) {
            return $answer->exitCode() === 127
                ? 'Composer isn’t installed on this server.'
                : 'Packagist gave no answer: '.Str::limit(trim((string) preg_replace('/\s+/', ' ', $answer->errorOutput())), 200);
        }

        $found = [];

        foreach ($said['advisories'] as $package => $advisories) {
            foreach ((array) $advisories as $advisory) {
                if (is_array($advisory)) {
                    $id = $advisory['cve'] ?? $advisory['advisoryId'] ?? null;
                    $found[] = ['package' => (string) $package, 'id' => is_string($id) ? $id : '', 'title' => Str::limit(is_string($advisory['title'] ?? null) ? $advisory['title'] : '', 120)];
                }
            }
        }

        self::remember($found);

        return null;
    }

    /**
     * @param  list<array{package: string, id: string, title: string}>  $found
     */
    public static function remember(array $found): void
    {
        Cache::forever(self::KEY, ['at' => now()->getTimestamp(), 'found' => $found]);
    }

    /**
     * The last answer, or null before the first.
     *
     * @return array{at: CarbonImmutable, found: list<array{package: string, id: string, title: string}>}|null
     */
    public static function last(): ?array
    {
        /** @var array{at: int, found: list<array{package: string, id: string, title: string}>}|null $last */
        $last = Cache::get(self::KEY);

        return is_array($last) ? ['at' => CarbonImmutable::createFromTimestampUTC($last['at']), 'found' => $last['found']] : null;
    }
}
