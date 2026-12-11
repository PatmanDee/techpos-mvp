<?php

use App\Domain\Licensing\Module;
use App\Http\Controllers\Admin\ClientController;
use App\Http\Controllers\Admin\ClientLicenceController;
use App\Http\Controllers\Admin\ImttRateController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\SharedCatalogueController;
use App\Http\Controllers\Admin\TaxRateController;
use Illuminate\Support\Facades\Route;

/*
| The ZimOrbit operator console (ADR 0015, ADR 0016). Hidden (404) from
| anyone who is not an operator; operators need 2FA.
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

        // A client's licence (ADR 0016).
        Route::put('clients/{business}/plan', [ClientLicenceController::class, 'plan'])->name('clients.plan');
        Route::put('clients/{business}/add-ons', [ClientLicenceController::class, 'addOns'])->name('clients.add-ons');
        Route::post('clients/{business}/renew', [ClientLicenceController::class, 'renew'])->name('clients.renew');
        Route::post('clients/{business}/suspend', [ClientLicenceController::class, 'suspend'])->name('clients.suspend');
        Route::post('clients/{business}/reactivate', [ClientLicenceController::class, 'reactivate'])->name('clients.reactivate');

        // Plans and add-on prices (ADR 0016).
        Route::get('plans', [PlanController::class, 'index'])->name('plans.index');
        Route::post('plans', [PlanController::class, 'store'])->name('plans.store');
        Route::put('plans/{plan}', [PlanController::class, 'update'])->name('plans.update');
        Route::post('plans/{plan}/archive', [PlanController::class, 'archive'])->name('plans.archive');
        Route::put('add-ons/{module}', [PlanController::class, 'addOnPrice'])
            ->whereIn('module', Module::keys(Module::addOns()))
            ->name('add-ons.update');

        // National VAT rates (ADR 0017).
        Route::get('tax-rates', [TaxRateController::class, 'index'])->name('tax-rates.index');
        Route::post('tax-rates', [TaxRateController::class, 'store'])->name('tax-rates.store');

        // National IMTT rates (ADR 0019).
        // The shared barcode catalogue (ADR 0023).
        Route::get('catalogue', [SharedCatalogueController::class, 'index'])->name('catalogue.index');
        Route::get('catalogue/suggestions', [SharedCatalogueController::class, 'suggestions'])->name('catalogue.suggestions');
        Route::get('catalogue/template', [SharedCatalogueController::class, 'template'])->name('catalogue.template');
        Route::post('catalogue/import', [SharedCatalogueController::class, 'import'])->name('catalogue.import');
        Route::get('catalogue/{barcode}', [SharedCatalogueController::class, 'show'])->where('barcode', '[0-9]{8}|[0-9]{12,14}')->name('catalogue.show');
        Route::put('catalogue/{barcode}', [SharedCatalogueController::class, 'update'])->where('barcode', '[0-9]{8}|[0-9]{12,14}')->name('catalogue.update');
        Route::post('catalogue/{barcode}/reject', [SharedCatalogueController::class, 'reject'])->where('barcode', '[0-9]{8}|[0-9]{12,14}')->name('catalogue.reject');

        Route::get('imtt-rates', [ImttRateController::class, 'index'])->name('imtt-rates.index');
        Route::post('imtt-rates', [ImttRateController::class, 'store'])->name('imtt-rates.store');
    });
