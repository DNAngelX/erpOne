<?php

namespace App\Foundation\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ApiResponse
{
    public static function success(Request $request, mixed $data, int $status = 200, ?array $meta = null): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'request_id' => $request->attributes->get('request_id'),
            ...($meta === null ? [] : ['meta' => $meta]),
        ], $status);
    }

    public static function error(Request $request, int $status, string $code, string $message, array $details = [], array $headers = []): JsonResponse
    {
        return response()->json([
            'error' => ['code' => $code, 'message' => $message, 'details' => (object) $details],
            'request_id' => $request->attributes->get('request_id'),
        ], $status, $headers);
    }
}
