<?php

use App\Http\Controllers\Node\NodeApiController;
use Illuminate\Support\Facades\Route;

/*
 * Node API v1, mounted at /internal/node/v1 behind VerifyNodeRequest (see bootstrap/app.php).
 * Served only by the internal nginx vhost on the WireGuard tunnel. Protocol: docs/node-protocol.md.
 */
Route::post('heartbeat', [NodeApiController::class, 'heartbeat']);
Route::post('jobs/lease', [NodeApiController::class, 'lease']);
Route::post('jobs/{uuid}/result', [NodeApiController::class, 'result'])->whereUuid('uuid');
Route::post('poll-messages', [NodeApiController::class, 'pollMessage']);
