<?php

use App\Modules\SettingsTenant\Http\StoreController;
use Illuminate\Support\Facades\Route;

Route::get('tenants/{tenantId}/stores', [StoreController::class, 'index'])
    ->whereUlid('tenantId')
    ->middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant', 'permission:settings.stores.read'])
    ->name('tenants.stores.index');
