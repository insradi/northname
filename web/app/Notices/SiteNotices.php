<?php

namespace App\Notices;

use App\Enums\CustomerNoticeStatus;
use App\Models\CustomerNotice;
use App\Support\Localization\Locales;
use Illuminate\Support\Facades\Cache;

/**
 * Notices that stand on every page of the site (P56): maintenance, an incident, a shop that closes down. It is the one way to
 * tell customers something while email doesn't work.
 */
final class SiteNotices
{
    private const KEY = 'notices:site';

    /** Every page asks, so the answer is kept for a while. A change is seen at once (forget()). */
    private const SECONDS = 300;

    /** More than this would push the page out of sight. */
    private const MOST = 3;

    /**
     * Those of this moment, the newest first, in the reader's language.
     *
     * @param  mixed  $except  The one the page itself is about, by its UUID
     * @return list<array{uuid: string, subject: string}>
     */
    public static function current(mixed $except = null): array
    {
        /** @var list<array{uuid: string, until: int, subjects: array<string, string>}> $notices */
        $notices = Cache::remember(self::KEY, self::SECONDS, fn (): array => CustomerNotice::query()
            ->where('status', '!=', CustomerNoticeStatus::Draft->value)
            ->where('shown_until', '>', now())
            ->latest('started_at')
            ->limit(self::MOST)
            ->get()
            ->map(fn (CustomerNotice $notice): array => [
                'uuid' => $notice->uuid,
                'until' => (int) $notice->shown_until?->getTimestamp(),
                'subjects' => array_combine(Locales::codes(), array_map(fn (string $locale): string => $notice->text($locale)->subject, Locales::codes())),
            ])
            ->values()
            ->all());

        $now = now()->getTimestamp();
        $current = [];

        foreach ($notices as $notice) {
            if ($notice['until'] > $now && $notice['uuid'] !== $except) {
                $current[] = ['uuid' => $notice['uuid'], 'subject' => $notice['subjects'][app()->getLocale()] ?? $notice['subjects'][Locales::default()]];
            }
        }

        return $current;
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }
}
