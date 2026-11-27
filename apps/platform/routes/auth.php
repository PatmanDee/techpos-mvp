<?php

use App\Http\Controllers\Auth\ChoosePasswordController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\PhoneVerificationController;
use Illuminate\Support\Facades\Route;

/*
| Sign-in, sign-up and two-factor routes come from Fortify. These are the
| one-time-code flows Fortify does not have (ADR 0011).
*/

Route::middleware('guest')->group(function () {
    Route::get('forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::get('reset-password', [PasswordResetController::class, 'edit'])->name('password.reset');

    Route::middleware('throttle:one-time-codes')->group(function () {
        Route::post('forgot-password', [PasswordResetController::class, 'sendCode'])->name('password.code');
        Route::post('reset-password', [PasswordResetController::class, 'update'])->name('password.update');
    });
});

Route::middleware('auth')->group(function () {
    // ADR 0015: replacing a first password given out by an operator.
    Route::get('choose-password', [ChoosePasswordController::class, 'show'])->name('password.choose');
    Route::put('choose-password', [ChoosePasswordController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('password.choose.update');

    Route::get('verify-phone', [PhoneVerificationController::class, 'show'])->name('phone.verify');

    Route::middleware('throttle:one-time-codes')->group(function () {
        Route::post('verify-phone', [PhoneVerificationController::class, 'store'])->name('phone.verify.store');
        Route::post('verify-phone/resend', [PhoneVerificationController::class, 'resend'])->name('phone.verify.resend');
    });
});
