<?php

namespace App\Http\Middleware;

use App\Demo\Demo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages only a demo has (P76). Anywhere else they don't exist.
 */
class OnlyInDemo
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Demo::on(), 404);

        return $next($request);
    }
}
