<?php

use App\Http\Middleware\EnsureAtlasCompany;
use App\Http\Middleware\EnsureAtlasPermissions;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo(fn (Request $request): string => $request->is('platform', 'platform/*') ? '/platform' : '/dashboard');
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->is('platform', 'platform/*') ? '/platform/login' : '/login');
        // Accept the original scheme and host forwarded by ngrok / the reverse proxy
        // so generated asset URLs remain HTTPS when the app is exposed publicly.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->alias(['atlas.company' => EnsureAtlasCompany::class, 'atlas.permissions' => EnsureAtlasPermissions::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
