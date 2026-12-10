<?php

use App\Http\Controllers\Api\V1\Catalogue\ThumbnailController;
use App\Http\Controllers\Api\V1\Devices\DeviceController;
use App\Http\Controllers\Api\V1\Sync\SyncController;
use App\Http\Middleware\Api\EnsureActiveDevice;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 (ADR 0007)
|--------------------------------------------------------------------------
|
| Every route lives under /api/v1. Controllers are thin and organised by
| business area under App\Http\Controllers\Api\V1.
|
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', fn () => ['status' => 'ok'])->name('health');

    // Signing a POS device in (DEV-01): no device token yet.
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('devices/register/options', [DeviceController::class, 'options'])->name('devices.register.options');
        Route::post('devices/register', [DeviceController::class, 'register'])->name('devices.register');
        Route::post('devices/register/code', [DeviceController::class, 'requestCode'])->name('devices.register.code');
    });

    // Public keys PowerSync uses to check sync tokens (ADR 0012).
    Route::get('sync/jwks', [SyncController::class, 'jwks'])->name('sync.jwks');

    // Calls from registered, active devices.
    Route::middleware(['auth:sanctum', EnsureActiveDevice::class])->group(function () {
        Route::get('device', [DeviceController::class, 'show'])->name('device.show');
        Route::post('devices/{device}/deactivate', [DeviceController::class, 'deactivate'])->name('devices.deactivate');

        Route::post('sync/token', [SyncController::class, 'token'])->middleware('throttle:sync-token')->name('sync.token');
        Route::post('sync/upload', [SyncController::class, 'upload'])->middleware('throttle:sync-upload')->name('sync.upload');

        // PRD-15, ADR 0025 slice 7: Sell tile thumbnails, kept on the till for offline use.
        Route::get('catalogue/images/{image}/thumb', ThumbnailController::class)
            ->whereUuid('image')
            ->middleware('throttle:catalogue-images')
            ->name('catalogue.images.thumb');
    });
});
