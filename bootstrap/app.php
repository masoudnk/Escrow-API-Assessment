<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, \Throwable $exception, Request $request): Response {
            if ($request->is('api/*') && in_array($response->getStatusCode(), [401,403], true)) {
                $requestId = (string) Str::uuid();
                $response->headers->set('X-Request-ID', $requestId);
                Log::notice('escrow_access_denied', [
                    'status' => $response->getStatusCode(), 'method' => $request->method(),
                    'path' => $request->path(), 'request_id' => $requestId,
                ]);
            }
            return $response;
        });
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
