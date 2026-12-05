<?php

namespace App\Modules\SettingsUnits;

use Illuminate\Support\ServiceProvider;

final class SettingsUnitsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
