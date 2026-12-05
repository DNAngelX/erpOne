<?php

namespace App\Foundation\Http;

use Closure;
use Illuminate\Http\Request;
use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class JsonBody
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->isJson(), 415);
        try {
            $data = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400);
        }

        abort_unless($data instanceof stdClass, 400);

        return $next($request);
    }
}
