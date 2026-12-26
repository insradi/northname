<?php

namespace App\Settings;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PDOException;

/**
 * Encrypted settings store. Values are encrypted with APP_KEY in the database, and the cache only ever holds the
 * encrypted rows: decryption happens in memory, per read.
 */
final class SettingsRepository
{
    private const CACHE_KEY = 'northname.settings.rows';

    /**
     * @var array<string, array{value: ?string, fingerprint: ?string, updated_by: ?int, updated_at: ?string}>|null
     */
    private ?array $rows = null;

    public function get(string $group, string $key): mixed
    {
        $row = $this->rows()[$this->id($group, $key)] ?? null;

        if ($row === null || $row['value'] === null) {
            return null;
        }

        return Crypt::decrypt($row['value']);
    }

    public function has(string $group, string $key): bool
    {
        return ($this->rows()[$this->id($group, $key)]['value'] ?? null) !== null;
    }

    /**
     * Non-secret metadata for the admin UI.
     *
     * @return array{fingerprint: ?string, updated_by: ?int, updated_at: ?Carbon}|null
     */
    public function meta(string $group, string $key): ?array
    {
        $row = $this->rows()[$this->id($group, $key)] ?? null;

        if ($row === null || $row['value'] === null) {
            return null;
        }

        return [
            'fingerprint' => $row['fingerprint'],
            'updated_by' => $row['updated_by'],
            'updated_at' => $row['updated_at'] !== null ? Carbon::parse($row['updated_at']) : null,
        ];
    }

    public function set(string $group, string $key, mixed $value, ?User $by, bool $secret = false): void
    {
        Setting::query()->updateOrCreate(
            ['group' => $group, 'key' => $key],
            [
                'value' => $value === null ? null : Crypt::encrypt($value),
                'fingerprint' => $secret ? $this->fingerprint($value) : null,
                'updated_by' => $by?->getKey(),
            ],
        );

        $this->flush();
    }

    public function forget(string $group, string $key, ?User $by): void
    {
        $this->set($group, $key, null, $by);
    }

    public function flush(): void
    {
        $this->rows = null;
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array<string, array{value: ?string, fingerprint: ?string, updated_by: ?int, updated_at: ?string}>
     */
    private function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        try {
            /** @var array<string, array{value: ?string, fingerprint: ?string, updated_by: ?int, updated_at: ?string}> $rows */
            $rows = Cache::rememberForever(self::CACHE_KEY, fn (): array => Setting::query()
                ->get(['group', 'key', 'value', 'fingerprint', 'updated_by', 'updated_at'])
                ->mapWithKeys(fn (Setting $setting): array => [
                    $this->id($setting->group, $setting->key) => [
                        'value' => $setting->value,
                        'fingerprint' => $setting->fingerprint,
                        'updated_by' => $setting->updated_by,
                        'updated_at' => $setting->updated_at?->toIso8601String(),
                    ],
                ])
                ->all());
        } catch (QueryException|PDOException) {
            // No settings table yet (fresh install, composer scripts before migrating): behave as "nothing set",
            // and don't cache that.
            return [];
        }

        return $this->rows = $rows;
    }

    private function id(string $group, string $key): string
    {
        return $group.'.'.$key;
    }

    private function fingerprint(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return mb_strlen($value) >= 12 ? '…'.mb_substr($value, -4) : '…';
    }
}
