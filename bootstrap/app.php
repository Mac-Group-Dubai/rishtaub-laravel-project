<?php

use App\Http\Middleware\ApiErrorFormat;
use App\Support\ApiError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Keep function arguments (passwords, tokens) out of stack traces
ini_set('zend.exception_ignore_args', '1');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        channels: __DIR__.'/../routes/channels.php',
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // request id + one error format for every /api answer
        $middleware->append(ApiErrorFormat::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $wantsJson = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        // Every /api/* error is JSON, never an HTML page or a redirect
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $wantsJson($request));

        // Logging: a database error is written without its SQL and values (they hold emails and password hashes)
        $exceptions->report(function (QueryException $e) {
            Log::error('Database query failed', [
                'sql_state' => $e->errorInfo[0] ?? null,
                'driver_code' => $e->errorInfo[1] ?? null,
                'connection' => $e->connectionName ?? null,
                'detail' => ApiError::scrub((string) ($e->errorInfo[2] ?? $e->getMessage())),
                'file' => basename($e->getFile()),
                'line' => $e->getLine(),
            ]);
        })->stop();

        // 401
        $exceptions->render(function (AuthenticationException $e, Request $request) use ($wantsJson) {
            if (! $wantsJson($request)) {
                return null;
            }

            return response()->json(['message' => 'Unauthenticated.', 'code' => 'unauthenticated'], 401);
        });

        // 403, 404, 405, 409, 429 ... every error that has its own status code
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($wantsJson) {
            if (! $wantsJson($request)) {
                return null;
            }

            $status = $e->getStatusCode();
            $given = trim($e->getMessage());

            $message = match (true) {
                $status === 404, $status === 405 => ApiError::defaultMessage($status),
                $status === 429 => ApiError::retryMessage($e->getHeaders()['Retry-After'] ?? null),
                $status >= 500 => ApiError::defaultMessage($status),
                $given === '' || str_starts_with($given, 'This action is unauthorized') => ApiError::defaultMessage($status),
                default => $given,
            };

            return response()->json(
                ['message' => $message, 'code' => ApiError::codeFor($status)],
                $status,
                $e->getHeaders()
            );
        });

        // 500: anything unexpected. The caller gets a short message and a request id, the details stay in the log.
        $exceptions->render(function (Throwable $e, Request $request) use ($wantsJson) {
            if (! $wantsJson($request)
                || $e instanceof ValidationException
                || $e instanceof AuthenticationException
                || $e instanceof HttpExceptionInterface) {
                return null; // Laravel already has the right answer for these
            }

            $payload = [
                'message' => ApiError::defaultMessage(500),
                'code' => 'server_error',
            ];

            // Only on a developer machine (APP_DEBUG=true), and without SQL or values
            if (config('app.debug')) {
                $payload['debug'] = [
                    'exception' => get_class($e),
                    'message' => ApiError::scrub($e->getMessage()),
                    'file' => basename($e->getFile()),
                    'line' => $e->getLine(),
                ];
            }

            return response()->json($payload, 500);
        });
    })->create();
