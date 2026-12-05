<?php

use App\Modules\FinanceMethods\Http\PaymentMethodController;
use Illuminate\Support\Facades\Route;

Route::get('payment-methods', [PaymentMethodController::class, 'index'])
    ->middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant', 'permission:finance.methods.read'])
    ->name('payment-methods.index');
