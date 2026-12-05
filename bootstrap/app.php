<?php

use App\Foundation\Http\ApiErrors;
use App\Foundation\Http\JsonBody;
use App\Foundation\Http\RequestId;
use App\Modules\Identity\Http\RequirePermission;
use App\Modules\Identity\Http\ResolveTenant;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestId::class);
        $middleware->redirectGuestsTo(fn (Request $request) => null);
        $middleware->alias(['tenant' => ResolveTenant::class, 'permission' => RequirePermission::class, 'json' => JsonBody::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->context(fn () => app()->bound('request') ? ['request_id' => request()->attributes->get('request_id')] : []);
        $exceptions->report(ApiErrors::report(...));
        $exceptions->render(ApiErrors::render(...));
        $exceptions->dontFlash(['password', 'password_confirmation', 'token']);
    })->create();
