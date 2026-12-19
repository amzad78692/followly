<?php

namespace App\Http\Api;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The one error shape of /api/v1:
 *
 *     {"message": "…", "code": "validation_failed", "errors": {"email": ["…"]}}
 *
 * `code` is stable and meant for the app's logic; `message` is for people and may change.
 * `errors` is only present for validation failures.
 */
class ApiError
{
    /** Codes for the HTTP statuses the API returns. */
    public const CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        410 => 'gone',
        413 => 'payload_too_large',
        419 => 'session_expired',
        422 => 'validation_failed',
        426 => 'upgrade_required',
        429 => 'too_many_requests',
        500 => 'server_error',
        503 => 'service_unavailable',
    ];

    public static function applies(Request $request): bool
    {
        return $request->is('api/v1', 'api/v1/*');
    }

    /**
     * Laravel has already turned "model not found" into a 404 and "not allowed" into a 403
     * by the time this runs.
     */
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! static::applies($request)) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => static::response(422, $e->getMessage(), $e->errors()),
            $e instanceof AuthenticationException => static::response(401, __('Unauthenticated.')),
            $e instanceof HttpExceptionInterface => static::response(
                $e->getStatusCode(),
                // A 404's own message names the model class or route; the app has no use for either.
                $e->getStatusCode() === 404 || ! $e->getMessage() ? static::defaultMessage($e->getStatusCode()) : $e->getMessage(),
                headers: $e->getHeaders(),
            ),
            default => static::response(500, config('app.debug') ? $e->getMessage() : static::defaultMessage(500)),
        };
    }

    public static function response(int $status, string $message, ?array $errors = null, array $headers = []): JsonResponse
    {
        return new JsonResponse(array_filter([
            'message' => $message,
            'code' => static::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'error'),
            'errors' => $errors,
        ], fn ($value) => $value !== null), $status, $headers);
    }

    protected static function defaultMessage(int $status): string
    {
        return match ($status) {
            403 => __('This action is unauthorized.'),
            404 => __('Not found.'),
            405 => __('Method not allowed.'),
            429 => __('Too many requests. Please try again shortly.'),
            503 => __('Followly is down for maintenance. Please try again shortly.'),
            default => $status >= 500 ? __('Something went wrong on our side. Please try again.') : __('The request could not be completed.'),
        };
    }
}
