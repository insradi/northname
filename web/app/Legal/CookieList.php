<?php

namespace App\Legal;

use App\Invitations\Invitations;
use App\Privacy\Period;
use App\Support\Localization\Locales;

/**
 * Every cookie the site sets (P50), for the cookies page: its name, what it is for and how long it stays. All of them
 * are needed for something the visitor asked for, so none needs consent (Act 917/2014 § 205). LegalPagesTest looks at
 * what the pages really set and fails on a cookie that isn't here.
 */
final class CookieList
{
    /** The guard's own cookie is "remember_web_" and a hash. */
    public const REMEMBER = 'remember_web_…';

    /**
     * @return list<array{name: string, purpose: string, kept: string}>
     */
    public static function all(): array
    {
        $session = __(':period after you last opened a page', ['period' => Period::minutes(config()->integer('session.lifetime'))]);

        return [
            [
                'name' => config()->string('session.cookie'),
                // Where there are invitations (P71), the code of the link somebody came through waits there too.
                'purpose' => app(Invitations::class)->offered()
                    ? __('Keeps your cart together, remembers the invitation you came through, and keeps you signed in while you move from page to page.')
                    : __('Keeps your cart together, and keeps you signed in while you move from page to page.'),
                'kept' => $session,
            ],
            [
                'name' => 'XSRF-TOKEN',
                'purpose' => __('Shows that a form comes from our own page, so nobody can send one in your name.'),
                'kept' => $session,
            ],
            [
                'name' => Locales::COOKIE,
                'purpose' => __('Remembers the language you chose.'),
                'kept' => Period::days(intdiv(Locales::COOKIE_MINUTES, 24 * 60)),
            ],
            [
                'name' => self::REMEMBER,
                'purpose' => __('Keeps you signed in after you close the browser. Set only if you tick “Keep me signed in”.'),
                // Laravel's own period for it, in minutes, unless config/auth.php says otherwise.
                'kept' => Period::days(intdiv((int) config('auth.guards.web.remember', 576000), 24 * 60)),
            ],
        ];
    }

    public static function knows(string $cookie): bool
    {
        foreach (self::all() as ['name' => $name]) {
            if ($cookie === $name || ($name === self::REMEMBER && str_starts_with($cookie, 'remember_web_'))) {
                return true;
            }
        }

        return false;
    }
}
