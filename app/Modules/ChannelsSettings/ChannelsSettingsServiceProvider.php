<?php

namespace App\Modules\ChannelsSettings;

use App\Foundation\Channels\ChannelAccessOwnership;
use App\Foundation\Channels\ChannelAdapterAccess;
use App\Modules\ChannelsSettings\Application\PersistedChannelAdapterAccess;
use Illuminate\Support\ServiceProvider;

final class ChannelsSettingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ChannelAdapterAccess::class, PersistedChannelAdapterAccess::class);
        $this->app->when(PersistedChannelAdapterAccess::class)
            ->needs('$ownershipVerifiers')
            ->giveTagged(ChannelAccessOwnership::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
