<?php

use App\Api\ApiErrors;
use App\Api\ApiProblem;
use App\Http\Controllers\PulseController;
use App\Http\Middleware\Api\StartApiCall;
use App\Http\Middleware\ResolveLocale;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SignInKeepingLink;
use App\Http\Middleware\ThrottleEachRoute;
use App\Http\Middleware\VerifyNodeRequest;
use App\Models\User;
use App\Monitoring\ErrorPages;
use App\Settings\MissingSettingException;
use App\Support\Localization\Locales;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // The customer API (P74): no sessions, cookies or CSRF; every call carries a token. nginx lets this path past
            // staging's basic auth, whose header the token takes.
            Route::middleware(StartApiCall::class)
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api.php'));

            // Monitoring's pulse (P56), for whoever looks from outside. nginx lets this one address past staging's basic auth.
            Route::middleware('throttle:60,1')->get('up/monitoring', PulseController::class)->name('pulse');

            // Node API: no sessions or CSRF; every request is signed (docs/node-protocol.md).
            Route::middleware(VerifyNodeRequest::class)
                ->prefix('internal/node/v1')
                ->group(base_path('routes/node.php'));

            // Service box API (P60): the same signatures, with a secret and a vhost of its own.
            Route::middleware(VerifyNodeRequest::class.':service_box')
                ->prefix('internal/box/v1')
                ->group(base_path('routes/box.php'));

            // Payment gateway webhooks (P32–P34): no session, cookies or CSRF; each gateway verifies its own
            // deliveries. nginx lets this path past staging's basic auth.
            Route::middleware('throttle:120,1')
                ->prefix('payments/webhooks')
                ->group(base_path('routes/webhooks.php'));

            // Domain Connect's public API (P63): services read a domain's settings and whether their template is
            // supported. No session, cookies or CSRF; nginx lets this path past staging's basic auth.
            Route::middleware('throttle:60,1')
                ->prefix('domainconnect')
                ->group(base_path('routes/domainconnect.php'));

            // Email feedback (P44): Amazon SES bounce, complaint and delivery notifications through SNS. No session,
            // cookies or CSRF; every message must carry SNS's signature. nginx lets this path past staging's basic auth.
            Route::middleware('throttle:600,1')
                ->prefix('mail/webhooks')
                ->group(base_path('routes/mail.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Language (P12): the cookie only holds "en", "fi" or "sv", so it needn't be encrypted.
        $middleware->encryptCookies(except: [Locales::COOKIE]);
        $middleware->web(append: [ResolveLocale::class]);

        // What a browser may do with a page, for every page of ours; and a new password signs everybody out who had the old one (P51).
        $middleware->append(SecurityHeaders::class);
        $middleware->authenticateSessions();

        // A limit in numbers counts for its own route only.
        $middleware->alias(['throttle' => ThrottleEachRoute::class]);

        // Domain Connect links (P63): SignInKeepingLink must see a guest before `auth` does, which would remember the
        // link with its parameters sorted. Laravel orders middleware by this list, whatever order a route gives.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, SignInKeepingLink::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every refusal of the customer API looks the same, whatever threw it (P74).
        $exceptions->render(fn (Throwable $error, Request $request) => $request->is('api/*') ? ApiErrors::render($error, $request) : null);
        // A refusal is an answer, not a fault of ours.
        $exceptions->dontReport(ApiProblem::class);

        // Somebody got an error instead of an answer: noted for monitoring, which tells staff (P73).
        $exceptions->respond(function (Response $response, Throwable $error, Request $request): Response {
            ErrorPages::answered($response, $error, $request);

            return $response;
        });
        $exceptions->report(function (TypeError $error): void {
            ErrorPages::reported($error);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('internal/*') || $request->is('domainconnect/*') || $request->expectsJson(),
        );

        // A setting that hasn't been entered yet: tell staff where to set it, show everyone else a neutral message.
        $exceptions->render(function (MissingSettingException $exception, Request $request) {
            $user = $request->user();
            $message = $user instanceof User && $user->is_staff
                ? $exception->getMessage()
                : __('This service is temporarily unavailable. Please try again later.');

            return response($message, 503)->header('Content-Type', 'text/plain; charset=utf-8');
        });
    })->create();
