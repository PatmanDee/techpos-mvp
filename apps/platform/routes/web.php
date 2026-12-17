<?php

use App\Domain\Tenancy\Data\NewBusiness;
use App\Http\Controllers\Business\ActivityController;
use App\Http\Controllers\Business\BarcodeLookupController;
use App\Http\Controllers\Business\BusinessDetailsController;
use App\Http\Controllers\Business\CategoryController;
use App\Http\Controllers\Business\CounterController;
use App\Http\Controllers\Business\CreditBookController;
use App\Http\Controllers\Business\CreditImportController;
use App\Http\Controllers\Business\CurrencyController;
use App\Http\Controllers\Business\CurrentBusinessController;
use App\Http\Controllers\Business\CustomerController;
use App\Http\Controllers\Business\CustomerCreditController;
use App\Http\Controllers\Business\CustomerGroupController;
use App\Http\Controllers\Business\CustomerMessageController;
use App\Http\Controllers\Business\CustomerStatementController;
use App\Http\Controllers\Business\CustomerWalletController;
use App\Http\Controllers\Business\DeviceController;
use App\Http\Controllers\Business\EmployeeController;
use App\Http\Controllers\Business\ExchangeRateController;
use App\Http\Controllers\Business\ExpenseController;
use App\Http\Controllers\Business\GoodsReceiptController;
use App\Http\Controllers\Business\MessageController;
use App\Http\Controllers\Business\NotificationController;
use App\Http\Controllers\Business\OnboardingController;
use App\Http\Controllers\Business\PaymentCheckController;
use App\Http\Controllers\Business\PaymentMethodController;
use App\Http\Controllers\Business\PlanController;
use App\Http\Controllers\Business\PriceLevelController;
use App\Http\Controllers\Business\ProductBulkController;
use App\Http\Controllers\Business\ProductController;
use App\Http\Controllers\Business\ProductExportController;
use App\Http\Controllers\Business\ProductImageController;
use App\Http\Controllers\Business\ProductImportController;
use App\Http\Controllers\Business\ProfitController;
use App\Http\Controllers\Business\PurchaseOrderController;
use App\Http\Controllers\Business\RoleController;
use App\Http\Controllers\Business\SearchController;
use App\Http\Controllers\Business\ShiftController;
use App\Http\Controllers\Business\ShopController;
use App\Http\Controllers\Business\StockAdjustmentController;
use App\Http\Controllers\Business\StockCountController;
use App\Http\Controllers\Business\StockLevelController;
use App\Http\Controllers\Business\StoreCreditController;
use App\Http\Controllers\Business\SupplierController;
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
        Route::put('details/barcode-sharing', [BusinessDetailsController::class, 'barcodeSharing'])->name('details.barcode-sharing');
        Route::put('details/negative-stock', [BusinessDetailsController::class, 'negativeStock'])->name('details.negative-stock');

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

        Route::put('pricing', [CurrencyController::class, 'pricing'])->name('pricing.update');

        // Exchange rates (CUR-02, ADR 0018).
        Route::get('exchange-rates', [ExchangeRateController::class, 'index'])->name('exchange-rates.index');
        Route::post('exchange-rates', [ExchangeRateController::class, 'store'])->name('exchange-rates.store');

        // Payment methods, prices per method and fee rules (PAY-01 to PAY-12, CUR-09, ADR 0019).
        Route::get('payment-methods', [PaymentMethodController::class, 'index'])->name('payment-methods.index');
        Route::post('payment-methods', [PaymentMethodController::class, 'store'])->name('payment-methods.store');
        Route::get('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'show'])->name('payment-methods.show');
        Route::put('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update'])->name('payment-methods.update');
        Route::post('payment-methods/{paymentMethod}/archive', [PaymentMethodController::class, 'archive'])->name('payment-methods.archive');
        Route::post('payment-methods/{paymentMethod}/restore', [PaymentMethodController::class, 'restore'])->name('payment-methods.restore');
        Route::post('payment-methods/{paymentMethod}/prices', [PaymentMethodController::class, 'storePrice'])->name('payment-methods.prices.store');
        Route::post('payment-methods/{paymentMethod}/fees', [PaymentMethodController::class, 'storeFee'])->name('payment-methods.fees.store');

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

        // Who did what, and when (LPV-03, ADR 0024).
        Route::get('activity', [ActivityController::class, 'index'])->name('activity');

        // The navbar: search (Ctrl+/) and the notifications bell (ADR 0024).
        Route::get('search', SearchController::class)->middleware('throttle:60,1')->name('search');
        Route::get('notifications', NotificationController::class)->middleware('throttle:60,1')->name('notifications');

        // The catalogue (ADR 0017).
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::get('products/create', [ProductController::class, 'create'])->name('products.create');
        Route::get('products/export', ProductExportController::class)->name('products.export');
        Route::post('products', [ProductController::class, 'store'])->name('products.store');
        Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('products/{product}/archive', [ProductController::class, 'archive'])->name('products.archive');
        Route::post('products/{product}/restore', [ProductController::class, 'restore'])->name('products.restore');

        // Import from a CSV file (MIG-03, ADR 0022).
        // The shared barcode catalogue's prefill (ADR 0023).
        Route::get('catalogue/barcodes/{barcode}', BarcodeLookupController::class)
            ->where('barcode', '[A-Za-z0-9.\-]{1,64}')
            ->name('catalogue.barcode');

        Route::get('products/import', [ProductImportController::class, 'index'])->name('products.import.index');
        Route::get('products/import/template', [ProductImportController::class, 'template'])->name('products.import.template');
        Route::post('products/import', [ProductImportController::class, 'store'])->name('products.import.store');
        Route::get('products/import/{import}', [ProductImportController::class, 'show'])->name('products.import.show');
        Route::post('products/import/{import}', [ProductImportController::class, 'update'])->name('products.import.update');
        Route::get('products/import/{import}/errors', [ProductImportController::class, 'errors'])->name('products.import.errors');

        // Bulk edit of prices and categories (PRD-14, ADR 0021).
        Route::get('products/bulk', [ProductBulkController::class, 'show'])->name('products.bulk');
        Route::post('products/bulk/preview', [ProductBulkController::class, 'preview'])->name('products.bulk.preview');
        Route::post('products/bulk', [ProductBulkController::class, 'update'])->name('products.bulk.update');

        // Product images (PRD-01, PRD-15, ADR 0020).
        Route::post('products/{product}/images', [ProductImageController::class, 'store'])->name('products.images.store');
        Route::put('products/{product}/images', [ProductImageController::class, 'order'])->name('products.images.order');
        Route::get('products/{product}/images/{image}/{size}', [ProductImageController::class, 'show'])
            ->whereIn('size', ['full', 'thumb'])
            ->name('products.images.show');
        Route::delete('products/{product}/images/{image}', [ProductImageController::class, 'destroy'])->name('products.images.destroy');

        Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::post('categories/{category}/archive', [CategoryController::class, 'archive'])->name('categories.archive');

        Route::get('price-levels', [PriceLevelController::class, 'index'])->name('price-levels.index');
        Route::post('price-levels', [PriceLevelController::class, 'store'])->name('price-levels.store');
        Route::put('price-levels/{priceLevel}', [PriceLevelController::class, 'update'])->name('price-levels.update');
        Route::post('price-levels/{priceLevel}/archive', [PriceLevelController::class, 'archive'])->name('price-levels.archive');

        // Stock levels, history and adjustments (INV-01 to INV-08, ADR 0027).
        Route::get('stock', [StockLevelController::class, 'index'])->name('stock.index');
        Route::get('stock/items/{variant}', [StockLevelController::class, 'show'])->name('stock.show');
        Route::get('stock/lookup', [StockAdjustmentController::class, 'lookup'])->middleware('throttle:120,1')->name('stock.lookup');
        Route::get('stock/adjustments', [StockAdjustmentController::class, 'index'])->name('stock.adjustments.index');
        Route::get('stock/adjustments/create', [StockAdjustmentController::class, 'create'])->name('stock.adjustments.create');
        Route::post('stock/adjustments/preview', [StockAdjustmentController::class, 'preview'])->name('stock.adjustments.preview');
        Route::post('stock/adjustments', [StockAdjustmentController::class, 'store'])->name('stock.adjustments.store');
        Route::get('stock/adjustments/{adjustment}', [StockAdjustmentController::class, 'show'])->name('stock.adjustments.show');

        // Goods received and suppliers (SUP-01 to SUP-04, ADR 0028).
        Route::get('stock/receipts', [GoodsReceiptController::class, 'index'])->name('stock.receipts.index');
        Route::get('stock/receipts/create', [GoodsReceiptController::class, 'create'])->name('stock.receipts.create');
        Route::get('stock/receipts/lookup', [GoodsReceiptController::class, 'lookup'])->middleware('throttle:120,1')->name('stock.receipts.lookup');
        Route::post('stock/receipts/preview', [GoodsReceiptController::class, 'preview'])->name('stock.receipts.preview');
        Route::post('stock/receipts', [GoodsReceiptController::class, 'store'])->name('stock.receipts.store');
        Route::get('stock/receipts/{receipt}', [GoodsReceiptController::class, 'show'])->name('stock.receipts.show');
        Route::post('stock/receipts/{receipt}/reverse', [GoodsReceiptController::class, 'reverse'])->name('stock.receipts.reverse');

        // Orders to suppliers by WhatsApp (SUP-09, ADR 0028 part 10).
        Route::get('stock/orders', [PurchaseOrderController::class, 'index'])->name('stock.orders.index');
        Route::get('stock/orders/create', [PurchaseOrderController::class, 'create'])->name('stock.orders.create');
        Route::post('stock/orders', [PurchaseOrderController::class, 'store'])->name('stock.orders.store');
        Route::get('stock/orders/{order}', [PurchaseOrderController::class, 'show'])->name('stock.orders.show');

        // Stock counts (CNT-01 to CNT-08, ADR 0029).
        Route::get('stock/counts', [StockCountController::class, 'index'])->name('stock.counts.index');
        Route::get('stock/counts/create', [StockCountController::class, 'create'])->name('stock.counts.create');
        Route::get('stock/counts/lookup', [StockCountController::class, 'lookup'])->middleware('throttle:240,1')->name('stock.counts.lookup');
        Route::post('stock/counts', [StockCountController::class, 'store'])->name('stock.counts.store');
        Route::get('stock/counts/{count}', [StockCountController::class, 'show'])->name('stock.counts.show');
        Route::get('stock/counts/{count}/edit', [StockCountController::class, 'edit'])->name('stock.counts.edit');
        Route::put('stock/counts/{count}', [StockCountController::class, 'update'])->name('stock.counts.update');
        Route::post('stock/counts/{count}/start', [StockCountController::class, 'start'])->name('stock.counts.start');
        Route::post('stock/counts/{count}/entries', [StockCountController::class, 'entries'])->middleware('throttle:600,1')->name('stock.counts.entries');
        Route::post('stock/counts/{count}/finish', [StockCountController::class, 'finish'])->name('stock.counts.finish');
        Route::post('stock/counts/{count}/reopen', [StockCountController::class, 'reopen'])->name('stock.counts.reopen');
        Route::post('stock/counts/{count}/recount', [StockCountController::class, 'recount'])->name('stock.counts.recount');
        Route::post('stock/counts/{count}/cancel', [StockCountController::class, 'cancel'])->name('stock.counts.cancel');
        Route::post('stock/counts/{count}/post', [StockCountController::class, 'post'])->name('stock.counts.post');

        Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
        Route::get('suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create');
        Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::get('suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->name('suppliers.edit');
        Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
        Route::post('suppliers/{supplier}/archive', [SupplierController::class, 'archive'])->name('suppliers.archive');
        Route::post('suppliers/{supplier}/restore', [SupplierController::class, 'restore'])->name('suppliers.restore');

        // Customers, consent and groups (CUS-01 to CUS-05, ADR 0031).
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::get('customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::post('customers/{customer}/archive', [CustomerController::class, 'archive'])->name('customers.archive');
        Route::post('customers/{customer}/restore', [CustomerController::class, 'restore'])->name('customers.restore');
        Route::post('customers/{customer}/consent', [CustomerController::class, 'consent'])->name('customers.consent');
        Route::get('customers/{customer}/export', [CustomerController::class, 'export'])->name('customers.export');
        Route::post('customers/{customer}/erase', [CustomerController::class, 'erase'])->middleware('throttle:10,1')->name('customers.erase');
        // Store credit (WAL-01, WAL-05, ADR 0032).
        Route::post('customers/{customer}/wallet', [CustomerWalletController::class, 'adjust'])->name('customers.wallet.adjust');
        Route::get('store-credit', [StoreCreditController::class, 'index'])->name('store-credit.index');
        Route::get('store-credit/export', [StoreCreditController::class, 'export'])->name('store-credit.export');
        // The credit book (CRD-01, CRD-03, CRD-07, ADR 0033).
        Route::put('customers/{customer}/credit', [CustomerCreditController::class, 'settings'])->name('customers.credit.settings');
        Route::post('customers/{customer}/credit/payments', [CustomerCreditController::class, 'payment'])->name('customers.credit.payment');
        Route::post('customers/{customer}/credit/adjustments', [CustomerCreditController::class, 'adjust'])->name('customers.credit.adjust');
        Route::post('customers/{customer}/credit/opening', [CustomerCreditController::class, 'opening'])->name('customers.credit.opening');
        Route::get('credit-book', [CreditBookController::class, 'index'])->name('credit-book.index');
        Route::get('credit-book/export', [CreditBookController::class, 'export'])->name('credit-book.export');
        Route::get('credit-book/import', [CreditImportController::class, 'index'])->name('credit-book.import.index');
        Route::get('credit-book/import/template', [CreditImportController::class, 'template'])->name('credit-book.import.template');
        Route::post('credit-book/import', [CreditImportController::class, 'store'])->middleware('throttle:10,1')->name('credit-book.import.store');
        // Shifts and cash-up (SHF-07, SHF-08, SHF-09, ADR 0034).
        Route::get('shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::get('shifts/export', [ShiftController::class, 'export'])->middleware('throttle:10,1')->name('shifts.export');
        Route::get('shifts/{shift}', [ShiftController::class, 'show'])->whereUuid('shift')->name('shifts.show');
        Route::post('shifts/{shift}/close', [ShiftController::class, 'close'])->whereUuid('shift')->name('shifts.close');
        // Checking electronic payments (PAY-10, PAY-11, LPV-06, ADR 0036).
        Route::get('payment-checks', [PaymentCheckController::class, 'index'])->name('payment-checks.index');
        Route::get('payment-checks/export', [PaymentCheckController::class, 'export'])->middleware('throttle:10,1')->name('payment-checks.export');
        Route::get('payment-checks/{tender}', [PaymentCheckController::class, 'show'])->whereUuid('tender')->name('payment-checks.show');
        Route::post('payment-checks/{tender}/accept', [PaymentCheckController::class, 'accept'])->whereUuid('tender')->name('payment-checks.accept');
        Route::post('payment-checks/{tender}/not-received', [PaymentCheckController::class, 'notReceived'])->whereUuid('tender')->name('payment-checks.not-received');
        Route::post('payment-checks/{tender}/undo', [PaymentCheckController::class, 'undo'])->whereUuid('tender')->name('payment-checks.undo');
        // Expenses and simple profit (EXP-01, EXP-03, SHF-03, ADR 0035).
        Route::get('expenses', [ExpenseController::class, 'index'])->name('expenses.index');
        Route::get('expenses/create', [ExpenseController::class, 'create'])->name('expenses.create');
        Route::post('expenses', [ExpenseController::class, 'store'])->name('expenses.store');
        Route::post('expenses/pay-outs/{event}', [ExpenseController::class, 'payOut'])->whereUuid('event')->name('expenses.pay-out');
        Route::post('expenses/{expense}/reverse', [ExpenseController::class, 'reverse'])->whereUuid('expense')->name('expenses.reverse');
        Route::get('expenses/{expense}/photo', [ExpenseController::class, 'photo'])->whereUuid('expense')->name('expenses.photo');
        Route::get('profit', ProfitController::class)->name('profit');
        // Messages to customers (NOT-01, NOT-05, ADR 0032 part 9).
        Route::post('customers/{customer}/messages/wallet', [CustomerMessageController::class, 'wallet'])->middleware('throttle:20,1')->name('customers.messages.wallet');
        Route::post('customers/{customer}/messages/statement', [CustomerMessageController::class, 'statement'])->middleware('throttle:20,1')->name('customers.messages.statement');
        Route::post('customers/{customer}/messages/reminder', [CustomerMessageController::class, 'reminder'])->middleware('throttle:20,1')->name('customers.messages.reminder');
        Route::get('customers/{customer}/statement', [CustomerStatementController::class, 'show'])->name('customers.statement');
        Route::get('messages', [MessageController::class, 'index'])->name('messages.index');
        Route::get('customer-groups', [CustomerGroupController::class, 'index'])->name('customer-groups.index');
        Route::post('customer-groups', [CustomerGroupController::class, 'store'])->name('customer-groups.store');
        Route::put('customer-groups/{customerGroup}', [CustomerGroupController::class, 'update'])->name('customer-groups.update');
        Route::post('customer-groups/{customerGroup}/archive', [CustomerGroupController::class, 'archive'])->name('customer-groups.archive');
        Route::post('customer-groups/{customerGroup}/restore', [CustomerGroupController::class, 'restore'])->name('customer-groups.restore');

        // The plan and licence, read-only for the owner (ADR 0016).
        Route::get('plan', [PlanController::class, 'show'])->name('plan');

        Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
        Route::post('devices/{device}/deactivate', [DeviceController::class, 'deactivate'])->name('devices.deactivate');
    });
});

require __DIR__.'/admin.php';
require __DIR__.'/auth.php';
require __DIR__.'/settings.php';
