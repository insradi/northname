<?php

use App\Api\Spec\Endpoints;
use App\Http\Controllers\Api\DescriptionController;
use App\Http\Middleware\Api\AuthenticateApiToken;
use App\Http\Middleware\Api\CheckApiCall;
use App\Http\Middleware\Api\KeepApiAnswer;
use App\Http\Middleware\Api\LimitApiCalls;
use Illuminate\Support\Facades\Route;

// The customer API (P74), under /api/v1. Its calls are listed in App\Api\Spec\Endpoints and nowhere else.

// What the API is, for programs: open to everybody, like the page made from it (/developers).
Route::get('/openapi.json', DescriptionController::class)->middleware('throttle:60,1')->name('description');

Route::middleware([AuthenticateApiToken::class, LimitApiCalls::class, CheckApiCall::class, KeepApiAnswer::class])->group(function (): void {
    foreach (Endpoints::all() as $endpoint) {
        Route::match([$endpoint->method], $endpoint->uri, $endpoint->action)->name($endpoint->id);
    }
});
