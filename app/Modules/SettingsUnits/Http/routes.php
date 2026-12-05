<?php

use App\Modules\SettingsUnits\Http\UnitController;
use Illuminate\Support\Facades\Route;

Route::get('units', [UnitController::class, 'index'])
    ->middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant', 'permission:settings.units.read'])
    ->name('units.index');
