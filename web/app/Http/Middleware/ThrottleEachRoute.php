<?php

namespace App\Http\Middleware;

use App\Privacy\IpAddress;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Laravel's `throttle`, with a count of its own for each route.
 *
 * Laravel counts everything a person does that has a limit in numbers (`throttle:10,1`) together: whoever changed ten DNS
 * records in a minute was told "Too Many Requests" by "Renew", and couldn't even confirm their password. Limits with a
 * name (`throttle:login`) say themselves what they count, and work as in Laravel.
 *
 * A guest is counted by network (P51): an IPv4 address, or the /64 that one subscriber has of IPv6. Laravel counts single addresses,
 * and a /64 has more of those than any limit.
 */
class ThrottleEachRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();

        $who = $request->user() === null
            ? sha1($route?->getDomain().'|'.IpAddress::subscriber((string) $request->ip()))
            : parent::resolveRequestSignature($request);

        return $who.'|'.sha1($route?->getName() ?? $route?->uri() ?? '');
    }
}
