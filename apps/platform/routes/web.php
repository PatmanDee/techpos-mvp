<?php

use App\Domain\Tenancy\Data\NewBusiness;
use App\Http\Controllers\Business\BusinessDetailsController;
use App\Http\Controllers\Business\CounterController;
use App\Http\Controllers\Business\CurrencyController;
use App\Http\Controllers\Business\CurrentBusinessController;
use App\Http\Controllers\Business\DeviceController;
use App\Http\Controllers\Business\EmployeeController;
use App\Http\Controllers\Business\OnboardingController;
use App\Http\Controllers\Business\PlanController;
use App\Http\Controllers\Business\RoleController;
use App\Http\Controllers\Business\ShopController;
use App\Http\Controllers\DashboardController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// No public page here: the public website is apps/website.
Route::get('/', fn (Request $request): RedirectResponse => $request->user() === null
    ? to_route('login')
    : to_route('dashboard'))->name('home');

// Signed in with a verified phone, but not yet inside a business.
Route::middleware(['auth', 'phone.verified', 'password.chosen'])->group(function () {
    Route::get('onboarding', [OnboardingController::class, 'create'])->name('onboarding.create');
    Route::post('onboarding', [OnboardingController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('onboarding.store');

    Route::get('businesses', [CurrentBusinessController::class, 'index'])->name('businesses.index');
    Route::put('current-business', [CurrentBusinessController::class, 'update'])->name('current-business.update');
});

// The back office proper: inside one business; owners need 2FA (ADR 0011).
// Read-only while the business's licence is suspended (ADR 0016).
Route::middleware(['auth', 'phone.verified', 'password.chosen', 'business', 'owner.2fa', 'licence.writable'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Business settings (ADR 0014). Each one is guarded by a policy.
    Route::prefix('business')->name('business.')->group(function () {
        Route::get('details', [BusinessDetailsController::class, 'edit'])->name('details.edit');
        Route::put('details', [BusinessDetailsController::class, 'update'])->name('details.update');

        Route::get('shops', [ShopController::class, 'index'])->name('shops.index');
        Route::post('shops', [ShopController::class, 'store'])->name('shops.store');
        Route::put('shops/{store}', [ShopController::class, 'update'])->name('shops.update');
        Route::post('shops/{store}/archive', [ShopController::class, 'archive'])->name('shops.archive');
        Route::post('shops/{store}/counters', [CounterController::class, 'store'])->name('counters.store');
        Route::put('counters/{counter}', [CounterController::class, 'update'])->name('counters.update');
        Route::post('counters/{counter}/archive', [CounterController::class, 'archive'])->name('counters.archive');

        Route::get('currencies', [CurrencyController::class, 'index'])->name('currencies.index');
        Route::put('currencies/{currency}', [CurrencyController::class, 'update'])
            ->whereIn('currency', NewBusiness::currencyCodes())
            ->name('currencies.update');

        Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');
        Route::get('employees/pin-suggestion', [EmployeeController::class, 'suggestPin'])
            ->middleware('throttle:30,1')
            ->name('employees.pin-suggestion');
        Route::put('employees/{membership}', [EmployeeController::class, 'update'])->name('employees.update');
        Route::put('employees/{membership}/pin', [EmployeeController::class, 'pin'])
            ->middleware('throttle:20,1')
            ->name('employees.pin');
        Route::post('employees/{membership}/deactivate', [EmployeeController::class, 'deactivate'])->name('employees.deactivate');

        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
        Route::put('roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::post('roles/{role}/archive', [RoleController::class, 'archive'])->name('roles.archive');

        // The plan and licence, read-only for the owner (ADR 0016).
        Route::get('plan', [PlanController::class, 'show'])->name('plan');

        Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
        Route::post('devices/{device}/deactivate', [DeviceController::class, 'deactivate'])->name('devices.deactivate');
    });
});

require __DIR__.'/admin.php';
require __DIR__.'/auth.php';
require __DIR__.'/settings.php';
