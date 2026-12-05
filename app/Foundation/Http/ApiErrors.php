<?php

namespace App\Foundation\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ApiErrors
{
    public static function report(Throwable $exception): ?bool
    {
        $request = app()->bound('request') ? request() : null;

        if (! $request?->is('api/*') && ! $exception instanceof QueryException) {
            return null;
        }

        Log::error('foundation.exception', [
            'exception_type' => $exception::class,
            'route' => $request?->route()?->getName(),
            'request_id' => $request?->attributes->get('request_id'),
        ]);

        return false;
    }

    public static function render(Throwable $exception, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        if ($exception instanceof ValidationException) {
            return ApiResponse::error($request, 422, 'validation_failed', 'The request failed validation.', $exception->errors());
        }

        $status = match (true) {
            $exception instanceof AuthenticationException => 401,
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            default => 500,
        };
        [$code, $message] = match ($status) {
            400 => ['bad_request', 'The request could not be read.'],
            401 => ['unauthenticated', 'Authentication is required or credentials are invalid.'],
            403 => ['forbidden', 'Access denied.'],
            404 => ['not_found', 'The requested resource was not found.'],
            405 => ['method_not_allowed', 'The method is not allowed.'],
            409 => ['conflict', 'The request conflicts with current state.'],
            415 => ['unsupported_media_type', 'A JSON request body is required.'],
            429 => ['rate_limited', 'Too many requests.'],
            default => $status >= 500 ? ['server_error', 'The request could not be completed.'] : ['request_failed', 'The request was rejected.'],
        };
        $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];
        if ($status === 401) {
            $headers['WWW-Authenticate'] = 'Bearer';
        }

        return ApiResponse::error($request, $status, $code, $message, headers: $headers);
    }
}
