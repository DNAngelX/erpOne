<?php

use App\Foundation\Modules;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

arch('domain code uses no Laravel or infrastructure dependencies')
    ->expect('App\Modules\Reference\Domain')
    ->not->toUse(['Illuminate', 'Laravel', 'App\Foundation', 'App\Modules\Reference\Models']);

arch('controllers delegate and do not depend on database or model classes')
    ->expect(['App\Modules\Reference\Http', 'App\Modules\Identity\Http'])
    ->not->toUse(['Illuminate\Support\Facades\DB', 'Illuminate\Database\Eloquent\Model', 'App\Modules\Reference\Models', 'App\Modules\Identity\Models']);

it('registers each module and keeps implementation imports inside the owner', function (): void {
    $registered = array_map(fn (string $class) => explode('\\', $class)[2], Modules::providers());
    $folders = array_map('basename', File::directories(app_path('Modules')));
    sort($registered);
    sort($folders);
    expect($registered)->toBe($folders)->not->toBeEmpty();

    foreach ($folders as $name) {
        expect(File::isFile(app_path("Modules/$name/Http/routes.php")))->toBeTrue();
        foreach (File::allFiles(app_path("Modules/$name")) as $file) {
            $code = $file->getContents();
            preg_match_all('~App\\\\Modules\\\\([A-Za-z0-9_]+)\\\\~', $code, $imports);
            expect(array_values(array_unique(array_diff($imports[1], [$name]))))->toBeEmpty("Cross-module access in $file");
            expect(preg_match('/\b(withoutGlobalScope[s]?|newQueryWithoutScopes|newModelQuery)\s*\(/', $code))->toBe(0);
        }
    }
});

it('mounts each reference route behind authentication, tenant and action permission middleware', function (): void {
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/entries')) {
            continue;
        }

        $permission = in_array('POST', $route->methods(), true) ? 'entries.write' : 'entries.read';
        expect($route->gatherMiddleware())->toContain('auth:sanctum', 'tenant', 'permission:'.$permission);
    }
});

it('enforces domain and HTTP boundaries for later registered modules', function (): void {
    foreach (File::directories(app_path('Modules')) as $directory) {
        $domain = $directory.'/Domain';
        if (File::isDirectory($domain)) {
            foreach (File::allFiles($domain) as $file) {
                $code = $file->getContents();
                expect(preg_match('~(?:Illuminate|Laravel|App\\\\Foundation|App\\\\Modules\\\\[A-Za-z0-9_]+\\\\(?:Models|Http|Application|Database))\\\\~', $code))
                    ->toBe(0, "Infrastructure dependency in domain file $file");
            }
        }

        foreach (File::allFiles($directory.'/Http') as $file) {
            $code = $file->getContents();
            expect(preg_match('~(?:Illuminate\\\\Database\\\\|Illuminate\\\\Support\\\\Facades\\\\DB\b|App\\\\Modules\\\\[A-Za-z0-9_]+\\\\Models\\\\)~', $code))
                ->toBe(0, "Direct data-access dependency in HTTP file $file");
        }
    }
});

it('requires explicit tenant authorization for every non-exempt native API route', function (): void {
    $exceptions = ['api.v1.health', 'api.v1.tokens.store', 'api.v1.tokens.destroy'];
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/')) {
            continue;
        }
        expect($route->uri())->toStartWith('api/v1/');
        if (in_array($route->getName(), $exceptions, true)) {
            continue;
        }

        $middleware = $route->gatherMiddleware();
        expect($middleware)->toContain('auth:sanctum', 'tenant');
        expect(collect($middleware)->contains(fn ($name) => is_string($name) && str_starts_with($name, 'permission:')))->toBeTrue();
    }
});
