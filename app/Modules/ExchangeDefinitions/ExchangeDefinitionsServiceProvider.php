<?php

namespace App\Modules\ExchangeDefinitions;

use Illuminate\Support\ServiceProvider;

final class ExchangeDefinitionsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
