<?php

namespace App\Modules\Identity;

use App\Foundation\Identity\TenantAuthorization;
use App\Modules\Identity\Application\TenantAccess;
use App\Modules\Identity\Console\ProvisionDemoIdentity;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TenantAuthorization::class, TenantAccess::class);
    }

    public function boot(): void
    {
        Relation::morphMap(['identity_user' => User::class]);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([ProvisionDemoIdentity::class]);
        }
    }
}
