<?php

use App\Http\Controllers\Api\V1\Devices\DeviceController;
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
        Route::post('devices/register', [DeviceController::class, 'register'])->name('devices.register');
        Route::post('devices/register/code', [DeviceController::class, 'requestCode'])->name('devices.register.code');
    });

    // Calls from registered, active devices.
    Route::middleware(['auth:sanctum', EnsureActiveDevice::class])->group(function () {
        Route::get('device', [DeviceController::class, 'show'])->name('device.show');
        Route::post('devices/{device}/deactivate', [DeviceController::class, 'deactivate'])->name('devices.deactivate');
    });
});
