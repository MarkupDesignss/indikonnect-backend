<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\OutboundApiAuth;
use App\Http\Middleware\RegistrationLogger;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {

        // Exclude contact routes from CSRF protection
        $middleware->validateCsrfTokens(except: [
            'contact/*',
        ]);

        // Daily registration logging middleware
        $middleware->appendToGroup(
            'api',
            RegistrationLogger::class
        );

        $middleware->appendToGroup('api', \App\Http\Middleware\RequireResolvedPortalIdentity::class);

        // Middleware aliases
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'optional.auth' => \App\Http\Middleware\OptionalAuth::class,
            'permission' => \App\Http\Middleware\AdminPermission::class,
            'outbound.api' => OutboundApiAuth::class,
        ]);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->create();