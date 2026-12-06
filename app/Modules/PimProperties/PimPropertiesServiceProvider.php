<?php

namespace App\Modules\PimProperties;

use Illuminate\Support\ServiceProvider;

final class PimPropertiesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
