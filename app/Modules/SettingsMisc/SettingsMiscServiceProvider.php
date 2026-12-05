<?php

namespace App\Modules\SettingsMisc;

use Illuminate\Support\ServiceProvider;

final class SettingsMiscServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
