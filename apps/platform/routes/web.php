<?php

use App\Http\Controllers\Business\CurrentBusinessController;
use App\Http\Controllers\Business\OnboardingController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', fn () => Inertia::render('welcome'))->name('home');

// Signed in with a verified phone, but not yet inside a business.
Route::middleware(['auth', 'phone.verified'])->group(function () {
    Route::get('onboarding', [OnboardingController::class, 'create'])->name('onboarding.create');
    Route::post('onboarding', [OnboardingController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('onboarding.store');

    Route::get('businesses', [CurrentBusinessController::class, 'index'])->name('businesses.index');
    Route::put('current-business', [CurrentBusinessController::class, 'update'])->name('current-business.update');
});

// The back office proper: inside one business; owners need 2FA (ADR 0011).
Route::middleware(['auth', 'phone.verified', 'business', 'owner.2fa'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
});

require __DIR__.'/auth.php';
require __DIR__.'/settings.php';
