<?php

namespace App\Modules\FilesStorage;

use App\Modules\FilesStorage\Application\BinarySource;
use App\Modules\FilesStorage\Infrastructure\LocalBinarySource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

final class FilesStorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BinarySource::class, static fn (): BinarySource => new LocalBinarySource(Storage::build([
            'driver' => 'local',
            'root' => storage_path('app/historical-files'),
        ])));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
