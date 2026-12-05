<?php

namespace App\Modules\SettingsTenant;

use App\Foundation\Settings\AccountingLocationIdentity;
use App\Modules\SettingsTenant\Application\FindAccountingLocationIdentity;
use Illuminate\Support\ServiceProvider;

final class SettingsTenantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccountingLocationIdentity::class, FindAccountingLocationIdentity::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
