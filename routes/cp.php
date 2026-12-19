<?php

use Illuminate\Support\Facades\Route;
use studioespresso\janitor\Http\Controllers\UsageController;
use studioespresso\janitor\Http\Controllers\UtilityController;
use studioespresso\janitor\Janitor;

// The CP route group adds `auth` and `can:accessCp`
Route::prefix('janitor')->group(function () {
    Route::middleware('can:utility:janitor')->group(function () {
        Route::post('scan', [UtilityController::class, 'scan']);
        Route::get('status', [UtilityController::class, 'status']);
        Route::post('trash', [UtilityController::class, 'trash'])->middleware('can:'.Janitor::PERMISSION_TRASH);
    });

    // The asset editor's "Used in" panel: anyone who can open the asset (checked in the controller)
    Route::get('usage/{assetId}', UsageController::class)->whereNumber('assetId');
});
