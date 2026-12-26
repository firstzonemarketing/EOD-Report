<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        $middleware->trimStrings(except: ['Password']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['Password']);
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $status = match (true) {
                $exception instanceof ValidationException => 422,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };
            $error = $status >= 500 ? 'Portal request failed.' : ($exception->getMessage() ?: 'Request failed.');
            if ($status === 404) {
                $error = 'Record or endpoint unavailable.';
            }

            return response()->json(['success' => false, 'error' => $error]
                + ($exception instanceof ValidationException ? ['errors' => $exception->errors()] : []), $status,
                ($exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [])
                + ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        });
    })->create();
