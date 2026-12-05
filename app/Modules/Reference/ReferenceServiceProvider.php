<?php

namespace App\Modules\Reference;

use App\Modules\Reference\Console\RelayOutbox;
use App\Modules\Reference\Events\EntryCreated;
use App\Modules\Reference\Listeners\RecordEntryCreated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ReferenceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Event::listen(EntryCreated::class, RecordEntryCreated::class);

        if ($this->app->runningInConsole()) {
            $this->commands([RelayOutbox::class]);
        }
    }
}
