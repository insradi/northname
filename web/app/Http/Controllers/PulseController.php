<?php

namespace App\Http\Controllers;

use App\Monitoring\OutsideWatch;
use App\Monitoring\Pulse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Monitoring's pulse (P56) for whoever looks from outside: 200 while it is alive, 503 when nobody would hear of a problem. With
 * an address of its own (OutsideWatch::address) a machine is told why, and remembered as one that looked.
 */
class PulseController
{
    public function __invoke(Request $request, Pulse $pulse): Response
    {
        $watcher = OutsideWatch::who($request->query('watch'));

        if ($watcher !== null) {
            OutsideWatch::seen($watcher);
        }

        $problem = $pulse->problem();

        return response(match (true) {
            $problem === null => 'OK',
            $watcher === null => 'Not OK',
            default => $problem,
        }."\n", $problem === null ? 200 : 503, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
