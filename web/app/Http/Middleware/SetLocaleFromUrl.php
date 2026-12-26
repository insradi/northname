<?php

namespace App\Http\Middleware;

use App\Support\Localization\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages under /{locale}: the URL decides the language, and the choice is remembered for pages without a prefix.
 */
class SetLocaleFromUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = Locales::supportedOrNull($request->route('locale'));

        if ($locale === null) {
            abort(404);
        }

        Locales::apply($locale);

        if ($request->cookie(Locales::COOKIE) !== $locale) {
            Cookie::queue(Locales::COOKIE, $locale, Locales::COOKIE_MINUTES);
        }

        return $next($request);
    }
}
