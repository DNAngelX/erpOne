<?php

namespace App\Modules\SettingsBoards;

use Illuminate\Support\ServiceProvider;

final class SettingsBoardsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
