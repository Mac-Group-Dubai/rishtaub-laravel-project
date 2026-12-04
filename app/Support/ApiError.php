<?php

namespace App\Support;

/**
 * One place for the error format of the API:
 *   { "message": "...", "code": "...", "request_id": "...", "errors": { ... } (only for 422 validation) }
 */
class ApiError
{
    private const CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        413 => 'payload_too_large',
        415 => 'unsupported_media_type',
        419 => 'session_expired',
        422 => 'unprocessable',
        429 => 'too_many_requests',
        500 => 'server_error',
        502 => 'bad_gateway',
        503 => 'service_unavailable',
        504 => 'gateway_timeout',
    ];

    public static function codeFor(int $status, bool $hasValidationErrors = false): string
    {
        if ($status === 422 && $hasValidationErrors) {
            return 'validation_failed';
        }

        return self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'error');
    }

    public static function defaultMessage(int $status): string
    {
        return match (true) {
            $status === 400 => 'Bad request.',
            $status === 401 => 'Unauthenticated.',
            $status === 403 => 'You do not have permission to do this.',
            $status === 404 => 'Not found.',
            $status === 405 => 'Method not allowed.',
            $status === 409 => 'Conflict.',
            $status === 422 => 'The given data was invalid.',
            $status === 429 => 'Too many requests. Please try again later.',
            $status >= 500 => 'Something went wrong on our side. Please try again later.',
            default => 'Error.',
        };
    }

    // "Too many requests. Please try again in 42 seconds."
    public static function retryMessage(mixed $seconds): string
    {
        return is_numeric($seconds)
            ? 'Too many requests. Please try again in ' . (int) $seconds . ' seconds.'
            : self::defaultMessage(429);
    }

    /**
     * Makes an exception message safe to show or log: the SQL (with its values) is cut off
     * and the value of a "Duplicate entry" is hidden, because it is usually an email.
     */
    public static function scrub(string $message): string
    {
        $message = preg_replace('/\s*\((?:Connection:|SQL:).*$/s', '', $message) ?? $message;
        $message = preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '[hidden]' for key", $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}
