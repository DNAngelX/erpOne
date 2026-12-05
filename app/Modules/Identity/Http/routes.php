<?php

use App\Modules\Identity\Http\SessionController;
use Illuminate\Support\Facades\Route;

Route::post('tokens', [SessionController::class, 'store'])->middleware(['throttle:login', 'json'])->name('tokens.store');
Route::delete('tokens/current', [SessionController::class, 'destroy'])->middleware(['auth:sanctum', 'throttle:foundation-api'])->name('tokens.destroy');
