<?php

use App\Http\Api\ApiError;
use App\Http\Middleware\MobileClient;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The phone app's API. routes/api.php keeps the watch API (/api/watch, /api/mobile) unchanged.
        then: function () {
            Route::middleware(['api', MobileClient::class])
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api_v1.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web([
            SetLocale::class,
        ]);

        // Apple's cross-site POST carries no CSRF token; the provider's encrypted nonce cookie protects it instead.
        $middleware->validateCsrfTokens(except: ['auth/apple/callback']);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());

        // /api/v1 answers every error in one shape: {message, code, errors?}.
        $exceptions->render(ApiError::render(...));
    })->create();
