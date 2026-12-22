<?php

use App\Exceptions\ApiErrorRenderer;
use App\Exceptions\ApiException;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureMfaEnrolled;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        // Versioned API (Phase 4 §11): every endpoint lives under /api/v1.
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // First, so even early errors carry a correlation id.
        $middleware->prepend(AssignRequestId::class);
        // Defensive response headers on everything the backend sends.
        $middleware->append(SecurityHeaders::class);

        // Sanctum SPA (cookie) authentication for requests coming from the Next.js frontend.
        $middleware->statefulApi();
        // Payment gateway callbacks carry no session; they are authenticated by their signature instead.
        $middleware->validateCsrfTokens(except: ['api/v1/webhooks/*']);

        // /sanctum/csrf-cookie (web group) starts a database session per call: give it the public read limit (Phase 10.4).
        $middleware->web(append: ['throttle:public-read']);

        // Requests arrive through the Next.js proxy / Nginx.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);

        $middleware->alias([
            'role' => EnsureRole::class,
            'active' => EnsureUserIsActive::class,
            'mfa' => EnsureMfaEnrolled::class,
        ]);

        // API guests get a JSON 401 (never a redirect). Browser hits on web routes go to the frontend login.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*')
            ? null
            : config('uhc.frontend_url').'/login');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Always JSON for the API, whatever the Accept header says.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // One error envelope for every API error (App\Exceptions\ApiErrorRenderer).
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiErrorRenderer::render($e);
            }
        });

        // Business errors are expected outcomes, not bugs: don't fill the error log with them.
        $exceptions->dontReport([ApiException::class]);
    })->create();
