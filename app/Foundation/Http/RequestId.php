<?php

namespace App\Foundation\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class RequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/*')) {
            return $next($request);
        }

        $id = (string) Str::uuid();
        $request->attributes->set('request_id', $id);
        Context::add('request_id', $id);

        try {
            $response = $next($request);
            $response->headers->set('X-Request-ID', $id);
            Log::info('api.request', [
                'method' => $request->method(),
                'route' => $request->route()?->getName(),
                'status' => $response->getStatusCode(),
            ]);

            return $response;
        } finally {
            Context::forget('request_id');
        }
    }
}
