<?php

namespace App\Http\Middleware\Api;

use App\Api\ApiErrors;
use App\Support\Localization\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The outside of every call to the customer API (P74): an ID that is in the answer and in our log, English, and nothing kept
 * by anyone on the way.
 */
class StartApiCall
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) Str::uuid7();
        $request->attributes->set(ApiErrors::REQUEST_ID, $id);
        Context::add('api_request', $id);
        Locales::apply('en');

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
