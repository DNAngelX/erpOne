<?php

namespace App\Modules\CalendarRecords;

use Illuminate\Support\ServiceProvider;

final class CalendarRecordsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
