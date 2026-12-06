<?php

namespace App\Modules\PimAttributes;

use Illuminate\Support\ServiceProvider;

final class PimAttributesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
