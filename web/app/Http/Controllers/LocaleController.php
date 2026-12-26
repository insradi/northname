<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Localization\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class LocaleController
{
    /**
     * `/` sends visitors to the home page in their language (ResolveLocale has already picked it).
     */
    public function root(): RedirectResponse
    {
        return redirect()
            ->route('home', ['locale' => app()->getLocale()])
            ->header('Vary', 'Accept-Language, Cookie');
    }

    /**
     * The language switcher: remember the choice, make it the signed-in user's language for emails, and go back to
     * the same page in the new language.
     */
    public function switch(Request $request, string $locale): RedirectResponse
    {
        if (! Locales::isSupported($locale)) {
            abort(404);
        }

        $user = $request->user();

        if ($user instanceof User && $user->locale !== $locale) {
            $user->forceFill(['locale' => $locale])->save();
        }

        Cookie::queue(Locales::COOKIE, $locale, Locales::COOKIE_MINUTES);

        return redirect()->to($this->target($request->query('redirect'), $locale));
    }

    /**
     * Only paths on this site; a language prefix in the path is replaced by the new language.
     */
    private function target(mixed $redirect, string $locale): string
    {
        if (! is_string($redirect) || preg_match('#^/(?!/)[^\s\\\\]*$#', $redirect) !== 1) {
            return route('home', ['locale' => $locale]);
        }

        return preg_replace('#^/('.Locales::routePattern().')(?=/|\?|$)#', '/'.$locale, $redirect, 1) ?? $redirect;
    }
}
