<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * For every /api request:
 *  - gives it a request id (X-Request-Id header, also in the logs) so one failing call can be found again
 *  - makes every JSON error answer have the same fields: message, code, request_id
 */
class ApiErrorFormat
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/*')) {
            return $next($request);
        }

        $id = $this->requestId($request);
        $request->attributes->set('request_id', $id);

        // These go into every log line of this request. Never the body, headers, tokens or passwords.
        Context::add([
            'request_id' => $id,
            'method' => $request->method(),
            'path' => $request->path(),
            'ip' => $request->ip(),
        ]);

        $response = $next($request);

        $response->headers->set('X-Request-Id', $id);

        if ($response instanceof JsonResponse && $response->getStatusCode() >= 400) {
            $data = $response->getData(true);

            if (is_array($data)) {
                $status = $response->getStatusCode();

                $message = $data['message'] ?? null;
                $data['message'] = is_string($message) && $message !== '' ? $message : ApiError::defaultMessage($status);
                $data['code'] = $data['code'] ?? ApiError::codeFor($status, isset($data['errors']));
                $data['request_id'] = $id;

                $response->setData($data);
            }
        }

        return $response;
    }

    // A request id sent by the caller is kept when it looks harmless, otherwise a new one is made
    private function requestId(Request $request): string
    {
        $incoming = (string) $request->header('X-Request-Id', '');

        return preg_match('/^[A-Za-z0-9._-]{8,64}$/', $incoming) ? $incoming : (string) Str::uuid();
    }
}
