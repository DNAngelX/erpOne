<?php

namespace App\Modules\SettingsVat;

use Illuminate\Support\ServiceProvider;

final class SettingsVatServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
