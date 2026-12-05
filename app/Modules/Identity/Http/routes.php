<?php

use App\Modules\Identity\Http\CurrentIdentityController;
use App\Modules\Identity\Http\RoleController;
use App\Modules\Identity\Http\SessionController;
use Illuminate\Support\Facades\Route;

Route::post('tokens', [SessionController::class, 'store'])->middleware(['throttle:login', 'json'])->name('tokens.store');
Route::delete('tokens/current', [SessionController::class, 'destroy'])->middleware(['auth:sanctum', 'throttle:foundation-api'])->name('tokens.destroy');
Route::get('me', CurrentIdentityController::class)
    ->middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant', 'permission:identity.me.read'])
    ->name('me');
Route::get('roles', [RoleController::class, 'index'])
    ->middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant', 'permission:identity.roles.read'])
    ->name('roles.index');
