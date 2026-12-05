<?php

namespace App\Modules\Import;

use App\Foundation\Import\GuardedHistoricalRows;
use App\Foundation\Import\HistoricalImportReset;
use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Modules\Import\Application\ImportHistoricalRows;
use App\Modules\Import\Application\ResetHistoricalImport;
use Illuminate\Support\ServiceProvider;

final class ImportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(HistoricalRows::class, ImportHistoricalRows::class);
        $this->app->bind(GuardedHistoricalRows::class, ImportHistoricalRows::class);
        $this->app->bind(HistoricalSnapshotProgress::class, ImportHistoricalRows::class);
        $this->app->bind(HistoricalRowDispositions::class, ImportHistoricalRows::class);
        $this->app->bind(HistoricalImportReset::class, ResetHistoricalImport::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
