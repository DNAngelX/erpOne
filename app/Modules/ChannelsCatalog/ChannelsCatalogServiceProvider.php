<?php

namespace App\Modules\ChannelsCatalog;

use App\Foundation\Channels\OriginCatalog;
use App\Modules\ChannelsCatalog\Application\PersistedOriginCatalog;
use Illuminate\Support\ServiceProvider;

final class ChannelsCatalogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OriginCatalog::class, PersistedOriginCatalog::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
