<?php

use App\Http\Controllers\Admin\ClientController;
use Illuminate\Support\Facades\Route;

/*
| The Techpos operator console (ADR 0015). Hidden (404) from anyone who is
| not an operator; operators need 2FA.
*/

Route::middleware(['auth', 'phone.verified', 'password.chosen', 'platform.operator'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', [ClientController::class, 'index'])->name('clients.index');
        Route::get('clients/create', [ClientController::class, 'create'])->name('clients.create');
        Route::post('clients', [ClientController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('clients.store');
        Route::get('clients/{business}', [ClientController::class, 'show'])->name('clients.show');
        Route::post('clients/{business}/first-password', [ClientController::class, 'firstPassword'])
            ->middleware('throttle:10,1')
            ->name('clients.first-password');
    });
