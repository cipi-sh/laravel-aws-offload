<?php

use App\Http\Middleware\AddRuntimeHeader;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        // Cipi's health check, and the check of each release on Lambda before it goes live.
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Payment providers post without a CSRF token: the body's HMAC signature
        // is checked instead (App\Http\Controllers\WebhookController).
        $middleware->validateCsrfTokens(except: ['webhooks/*']);

        $middleware->append(AddRuntimeHeader::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'webhooks/*') || $request->expectsJson(),
        );
    })->create();
