<?php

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
});
