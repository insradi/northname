<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Localization\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the language for pages without a language prefix (sign-in, client area) and for `/`:
 * the remembered choice (cookie), then the signed-in user's preference, then the browser, then the default.
 * Pages under /en, /fi and /sv override it with SetLocaleFromUrl.
 */
class ResolveLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        Locales::apply(self::preferred($request));

        return $next($request);
    }

    public static function preferred(Request $request): string
    {
        $user = $request->user();

        return Locales::supportedOrNull($request->cookie(Locales::COOKIE))
            ?? ($user instanceof User ? Locales::supportedOrNull($user->locale) : null)
            ?? Locales::supportedOrNull($request->getPreferredLanguage(Locales::codes()))
            ?? Locales::default();
    }
}
