<?php

use App\Foundation\Http\HealthController;
use App\Foundation\Modules;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('health', HealthController::class)->name('health');
    Modules::registerApiRoutes();
});
