<?php

use App\Modules\SettingsVat\Http\VatSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('tenants/{tenantId}/settings')
    ->middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant', 'permission:settings.vat.read'])
    ->group(function (): void {
        Route::get('vat/effective', [VatSettingsController::class, 'effective'])
            ->whereUlid('tenantId')->name('settings.vat.effective');
        Route::get('posting-accounts', [VatSettingsController::class, 'postingAccounts'])
            ->whereUlid('tenantId')->name('settings.posting-accounts.index');
    });
