<?php

use App\Exceptions\Handler;
use App\Http\Middleware\AdminAuthMiddleware;
use App\Http\Middleware\ApiKeyRateLimitMiddleware;
use App\Http\Middleware\CorsMiddleware;
use App\Http\Middleware\RequestLogMiddleware;
use App\Http\Middleware\ValidateJsonBodyMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: [
            '10.42.0.0/16',
            '10.43.0.0/16',
            '127.0.0.1',
            '::1',
        ]);
        $middleware->replace(HandleCors::class, CorsMiddleware::class);
        $middleware->append(ValidateJsonBodyMiddleware::class);
        $middleware->append(RequestLogMiddleware::class);

        $middleware->alias([
            'admin.auth' => AdminAuthMiddleware::class,
            'api.key' => ApiKeyRateLimitMiddleware::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'toilet/*',
            'toilets/*',
            'places/*',
            'upload',
            'uploadSubmit/*',
            'deletePhoto/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        Handler::configure($exceptions);
    })->create();
