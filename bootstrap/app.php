<?php

use App\Http\Controllers\PixelforgeWebhookController;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Server-to-server and signed: outside the web group, so no session,
            // cookies or CSRF token (Pixelforge has none to send).
            Route::post('webhooks/pixelforge', PixelforgeWebhookController::class)
                ->name('webhooks.pixelforge');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // An Inertia form post that is rate limited (429) or whose session
        // expired (419) would otherwise show nothing useful: send the user back
        // to the form with a toast that says what happened.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();

            if (! $request->header('X-Inertia') || $request->isMethod('GET') || ! in_array($status, [419, 429], true)) {
                return $response;
            }

            $retryAfter = $e instanceof HttpExceptionInterface ? (int) ($e->getHeaders()['Retry-After'] ?? 0) : 0;

            Inertia::flash('toast', ['type' => 'error', 'message' => $status === 419
                ? 'This page expired. Please try again.'
                : 'Too many requests. Please wait '.max($retryAfter, 1).' seconds and try again.',
            ]);

            return back();
        });
    })->create();
