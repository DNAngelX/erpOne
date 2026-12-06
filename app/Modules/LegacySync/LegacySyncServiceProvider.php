<?php

namespace App\Modules\LegacySync;

use Illuminate\Support\ServiceProvider;

final class LegacySyncServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
