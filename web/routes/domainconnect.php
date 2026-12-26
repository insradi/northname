<?php

use App\Http\Controllers\DomainConnectController;
use Illuminate\Support\Facades\Route;

// Prefix domainconnect (bootstrap/app.php): Domain Connect's public API (P63), outside the web middleware (no session,
// cookies or CSRF). nginx lets this path past staging's basic auth, so services can reach it.
Route::get('/v2/domainTemplates/providers/{providerId}/services/{serviceId}', [DomainConnectController::class, 'template'])
    ->name('domain-connect.template');
Route::get('/v2/{domain}/settings', [DomainConnectController::class, 'settings'])->name('domain-connect.settings');
