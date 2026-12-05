<?php

namespace App\Modules\FinanceMethods;

use App\Foundation\Finance\PaymentMethodIdentity;
use App\Modules\FinanceMethods\Application\PaymentMethodCatalog;
use Illuminate\Support\ServiceProvider;

final class FinanceMethodsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentMethodIdentity::class, PaymentMethodCatalog::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
