<?php

use App\Modules\Reference\Http\EntryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:foundation-api', 'tenant'])->group(function (): void {
    Route::get('entries', [EntryController::class, 'index'])->middleware('permission:entries.read')->name('entries.index');
    Route::get('entries/{entry}', [EntryController::class, 'show'])->whereUlid('entry')->middleware('permission:entries.read')->name('entries.show');
    Route::post('entries', [EntryController::class, 'store'])->middleware(['permission:entries.write', 'json'])->name('entries.store');
});
