<?php

namespace App\Modules\SettingsGeo;

use App\Foundation\Settings\CountryIdentity;
use App\Modules\SettingsGeo\Application\FindCountryIdentity;
use Illuminate\Support\ServiceProvider;

final class SettingsGeoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CountryIdentity::class, FindCountryIdentity::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
