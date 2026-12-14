<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\NavigationAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(AssignRequestId::class);
        $middleware->statefulApi();
        
        // Trust proxies for HTTPS detection
        $middleware->trustProxies(at: '*');
        
        $middleware->alias([
            'navigation.access' => NavigationAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Laravel adds the user id; the request id comes from the log context.
        $exceptions->context(fn () => ['route' => request()->route()?->uri()]);
    })->create();
