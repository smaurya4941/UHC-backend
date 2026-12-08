<?php

namespace App\Exceptions;

use App\Support\RequestId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns every exception on /api/* into the one error envelope of the API contract
 * (Phase 4 §11, reviewed in r1.1):
 *
 *   {"error": {"code": "VALIDATION_FAILED", "message": "...", "fields": {"email": ["..."]}, "request_id": "uuid"}}
 *
 * Messages for 5xx are always generic: internals (SQL, paths, class names) never reach the client.
 */
class ApiErrorRenderer
{
    private const CODES = [
        400 => 'BAD_REQUEST',
        401 => 'UNAUTHENTICATED',
        403 => 'FORBIDDEN',
        404 => 'NOT_FOUND',
        405 => 'METHOD_NOT_ALLOWED',
        409 => 'CONFLICT',
        413 => 'PAYLOAD_TOO_LARGE',
        419 => 'CSRF_TOKEN_MISMATCH',
        422 => 'VALIDATION_FAILED',
        429 => 'TOO_MANY_REQUESTS',
        503 => 'SERVICE_UNAVAILABLE',
    ];

    private const MESSAGES = [
        401 => 'Please sign in to continue.',
        403 => 'You are not allowed to perform this action.',
        404 => 'Resource not found.',
        405 => 'This action is not supported.',
        419 => 'Your session has expired. Please refresh the page and try again.',
        429 => 'Too many requests. Please wait a moment and try again.',
        503 => 'The service is temporarily unavailable. Please try again shortly.',
    ];

    public static function render(Throwable $e): ?JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null; // already a deliberate response
        }

        [$status, $code, $message, $fields, $details, $headers] = match (true) {
            $e instanceof ApiException => [$e->status, $e->errorCode, $e->getMessage(), $e->fields, $e->details, []],
            $e instanceof ValidationException => [$e->status, 'VALIDATION_FAILED', $e->getMessage(), $e->errors(), [], []],
            $e instanceof AuthenticationException => [401, 'UNAUTHENTICATED', self::MESSAGES[401], [], [], []],
            $e instanceof HttpExceptionInterface => self::fromHttp($e),
            default => [500, 'SERVER_ERROR', 'Something went wrong. Please try again.', [], [], []],
        };

        $error = ['code' => $code, 'message' => $message, 'fields' => (object) $fields, 'request_id' => RequestId::current()];
        if ($details !== []) {
            $error['details'] = $details;
        }
        if ($status >= 500 && config('app.debug')) {
            $error['debug'] = ['exception' => $e::class, 'message' => $e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()];
        }

        return response()->json(['error' => $error], $status, $headers);
    }

    /** @return array{int, string, string, array, array, array} */
    private static function fromHttp(HttpExceptionInterface $e): array
    {
        $status = $e->getStatusCode();
        $code = self::CODES[$status] ?? ($status >= 500 ? 'SERVER_ERROR' : 'HTTP_'.$status);

        // Framework messages for these leak routes/models, so use our own wording.
        $message = self::MESSAGES[$status]
            ?? ($status < 500 && $e->getMessage() !== '' ? $e->getMessage() : 'Something went wrong. Please try again.');

        return [$status, $code, $message, [], [], $e->getHeaders()];
    }
}
