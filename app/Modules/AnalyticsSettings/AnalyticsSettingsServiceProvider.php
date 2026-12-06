<?php

namespace App\Modules\AnalyticsSettings;

use Illuminate\Support\ServiceProvider;

final class AnalyticsSettingsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
