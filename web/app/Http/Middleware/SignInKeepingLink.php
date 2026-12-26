<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a guest to sign in and back to exactly the link they opened (P63). Laravel's own redirect remembers the link
 * with its query string sorted, which breaks a Domain Connect signature: the service signed its parameters in its own
 * order. Put this before `auth` on such routes.
 */
class SignInKeepingLink
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null && $request->isMethod('GET')) {
            $query = $request->server('QUERY_STRING');
            $request->session()->put('url.intended', $request->url().(is_string($query) && $query !== '' ? '?'.$query : ''));

            return redirect()->route('login');
        }

        return $next($request);
    }
}
