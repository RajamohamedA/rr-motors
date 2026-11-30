<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerPaymentController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\StockController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile App API  —  /api/v1/...
|--------------------------------------------------------------------------
|
| Auth:    Authorization: Bearer {token}   (from POST /auth/login)
| Branch:  X-Branch-Id: {branch id}        (all branch-level routes)
| Format:  JSON. Errors use Laravel's { message, errors } shape.
|
| Permissions reuse the web app's roles (sales.view, customer.create...).
| See docs/mobile-api.md for request/response examples.
|
*/

Route::prefix('v1')->name('api.v1.')->group(function () {

    // ---- Public ------------------------------------------------------------
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('auth.login');

    // ---- Logged in, company level (no branch needed) --------------------
    Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {

        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::put('/me', [AuthController::class, 'updateProfile'])->name('me.update');
        Route::put('/me/password', [AuthController::class, 'updatePassword'])->name('me.password');

        // Branch management
        Route::get('/branches', [BranchController::class, 'index'])->name('branches.index');
        Route::get('/branches/{branch}', [BranchController::class, 'show'])
            ->whereNumber('branch')->name('branches.show');
        Route::post('/branches', [BranchController::class, 'store'])->name('branches.store');
        Route::put('/branches/{branch}', [BranchController::class, 'update'])
            ->whereNumber('branch')->name('branches.update');

        // ---- Branch level: requires X-Branch-Id ---------------------------
        Route::middleware('api.branch')->group(function () {

            Route::get('/dashboard', [DashboardController::class, 'index'])
                ->middleware('api.can:dashboard.view')->name('dashboard');

            Route::get('/lookups', [LookupController::class, 'index'])->name('lookups');

            // Inventory: products & stock
            Route::middleware('api.can:product.view|stock.view')->group(function () {
                Route::get('/products', [ProductController::class, 'index'])->name('products.index');
                Route::get('/products/{product}', [ProductController::class, 'show'])
                    ->whereNumber('product')->name('products.show');
                Route::get('/products/{product}/movements', [ProductController::class, 'movements'])
                    ->whereNumber('product')->name('products.movements');
                Route::get('/stock/summary', [StockController::class, 'summary'])->name('stock.summary');
                Route::get('/stock/restock', [StockController::class, 'restock'])->name('stock.restock');
            });
            Route::post('/products', [ProductController::class, 'store'])
                ->middleware('api.can:product.create')->name('products.store');
            Route::put('/products/{product}', [ProductController::class, 'update'])
                ->whereNumber('product')->middleware('api.can:product.edit')->name('products.update');

            Route::get('/stock-adjustments', [StockController::class, 'adjustments'])
                ->middleware('api.can:stock-adjustment.view|stock.adjust')->name('stock-adjustments.index');
            Route::post('/stock-adjustments', [StockController::class, 'adjust'])
                ->middleware('api.can:stock-adjustment.create|stock.adjust')->name('stock-adjustments.store');

            // Inventory: suppliers & purchases (stock in)
            Route::get('/suppliers', [PurchaseController::class, 'suppliers'])
                ->middleware('api.can:purchase.view|purchase.create')->name('suppliers.index');
            Route::get('/purchases', [PurchaseController::class, 'index'])
                ->middleware('api.can:purchase.view')->name('purchases.index');
            Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])
                ->whereNumber('purchase')->middleware('api.can:purchase.view')->name('purchases.show');
            Route::post('/purchases', [PurchaseController::class, 'store'])
                ->middleware('api.can:purchase.create')->name('purchases.store');

            // Sales & invoices
            Route::get('/sales/summary', [SaleController::class, 'summary'])
                ->middleware('api.can:sales.view|reports.view')->name('sales.summary');
            Route::get('/sales', [SaleController::class, 'index'])
                ->middleware('api.can:sales.view')->name('sales.index');
            Route::get('/sales/{sale}', [SaleController::class, 'show'])
                ->whereNumber('sale')->middleware('api.can:sales.view')->name('sales.show');
            Route::get('/sales/{sale}/pdf', [SaleController::class, 'pdf'])
                ->whereNumber('sale')->middleware('api.can:sales.view|sales.print')->name('sales.pdf');
            Route::post('/sales', [SaleController::class, 'store'])
                ->middleware('api.can:sales.create')->name('sales.store');

            // Customers
            Route::get('/customers', [CustomerController::class, 'index'])
                ->middleware('api.can:customer.view')->name('customers.index');
            Route::get('/customers/{customer}', [CustomerController::class, 'show'])
                ->whereNumber('customer')->middleware('api.can:customer.view|customer.show')->name('customers.show');
            Route::get('/customers/{customer}/ledger', [CustomerController::class, 'ledger'])
                ->whereNumber('customer')->middleware('api.can:customer.view|customer.show')->name('customers.ledger');
            Route::post('/customers', [CustomerController::class, 'store'])
                ->middleware('api.can:customer.create')->name('customers.store');
            Route::put('/customers/{customer}', [CustomerController::class, 'update'])
                ->whereNumber('customer')->middleware('api.can:customer.edit')->name('customers.update');
            Route::post('/customers/{customer}/add-to-branch', [CustomerController::class, 'addToBranch'])
                ->whereNumber('customer')->middleware('api.can:customer.create|customer.edit')->name('customers.add-to-branch');

            // Collect dues
            Route::get('/customer-payments', [CustomerPaymentController::class, 'index'])
                ->middleware('api.can:customer-payment.view')->name('customer-payments.index');
            Route::get('/customer-payments/{payment}', [CustomerPaymentController::class, 'show'])
                ->whereNumber('payment')->middleware('api.can:customer-payment.view|customer-payment.show')->name('customer-payments.show');
            Route::get('/customer-payments/{payment}/pdf', [CustomerPaymentController::class, 'pdf'])
                ->whereNumber('payment')->middleware('api.can:customer-payment.view|customer-payment.show')->name('customer-payments.pdf');
            Route::post('/customer-payments', [CustomerPaymentController::class, 'store'])
                ->middleware('api.can:customer-payment.create')->name('customer-payments.store');

            // Expenses
            Route::get('/expenses/categories', [ExpenseController::class, 'categories'])
                ->middleware('api.can:expense.view|expense.create')->name('expenses.categories');
            Route::get('/expenses', [ExpenseController::class, 'index'])
                ->middleware('api.can:expense.view')->name('expenses.index');
            Route::get('/expenses/{expense}', [ExpenseController::class, 'show'])
                ->whereNumber('expense')->middleware('api.can:expense.view|expense.show')->name('expenses.show');
            Route::post('/expenses', [ExpenseController::class, 'store'])
                ->middleware('api.can:expense.create')->name('expenses.store');
            Route::post('/expenses/{expense}/cancel', [ExpenseController::class, 'cancel'])
                ->whereNumber('expense')->middleware('api.can:expense.delete')->name('expenses.cancel');
        });
    });
});
