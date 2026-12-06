<?php

namespace App\Modules\ExchangeMonitoring;

use Illuminate\Support\ServiceProvider;

final class ExchangeMonitoringServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
