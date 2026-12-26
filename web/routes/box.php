<?php

use App\Http\Controllers\ServiceBox\BoxApiController;
use Illuminate\Support\Facades\Route;

/*
 * Service box API v1 (P60), mounted at /internal/box/v1 behind VerifyNodeRequest (see bootstrap/app.php).
 * Served only by the internal nginx vhost on the box's own WireGuard link (infra/scripts/16-service-box-link.sh).
 */
Route::post('sync', [BoxApiController::class, 'sync']);
Route::post('mail', [BoxApiController::class, 'mail']);
