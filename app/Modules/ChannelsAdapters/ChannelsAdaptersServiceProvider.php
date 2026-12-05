<?php

namespace App\Modules\ChannelsAdapters;

use App\Foundation\Channels\ProviderEventIngestor;
use App\Modules\ChannelsAdapters\Application\PersistedProviderEventIngestor;
use Illuminate\Support\ServiceProvider;

final class ChannelsAdaptersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProviderEventIngestor::class, PersistedProviderEventIngestor::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
