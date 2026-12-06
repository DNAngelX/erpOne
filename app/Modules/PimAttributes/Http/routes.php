<?php

use App\Modules\PimAttributes\Http\AttributeController;
use Illuminate\Support\Facades\Route;

Route::get('attributes', [AttributeController::class, 'index'])
    ->middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant', 'permission:pim.attributes.read'])
    ->name('attributes.index');
