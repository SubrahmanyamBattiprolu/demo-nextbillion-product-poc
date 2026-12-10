<?php

use App\Http\Controllers\Mock\EcommerceProductController;
use App\Http\Controllers\Mock\ErpProductController;
use App\Http\Controllers\Webhooks\ErpWebhookController;
use App\Http\Middleware\SimulateEcommerceFailures;
use Illuminate\Support\Facades\Route;

/*
| Mock ERP and eCommerce APIs, served under /api/mock/*.
| Registered only when config('mock_apis.enabled') is true (never by default
| in production).
*/
/*
| Inbound ERP webhooks (signed; see ErpWebhookController). Not a mock: always
| registered. 120 requests a minute per IP.
*/
Route::post('webhooks/erp/{integration}', ErpWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.erp');

if (config('mock_apis.enabled')) {
    Route::prefix('mock/erp')->name('mock.erp.')->group(function () {
        Route::get('products', [ErpProductController::class, 'index'])->name('products.index');
        Route::post('products', [ErpProductController::class, 'store'])->name('products.store');
        // Before products/{sku}, so "changes" is not taken for a SKU.
        Route::get('products/changes', [ErpProductController::class, 'changes'])->name('products.changes');
        Route::get('products/{sku}', [ErpProductController::class, 'show'])->name('products.show');
        Route::match(['put', 'patch'], 'products/{sku}', [ErpProductController::class, 'update'])->name('products.update');
        Route::delete('products/{sku}', [ErpProductController::class, 'destroy'])->name('products.destroy');
    });

    Route::prefix('mock/ecommerce')->name('mock.ecommerce.')
        ->middleware(SimulateEcommerceFailures::class)
        ->group(function () {
            Route::get('products', [EcommerceProductController::class, 'index'])->name('products.index');
            Route::post('products', [EcommerceProductController::class, 'store'])->name('products.store');
            Route::get('products/{sku}', [EcommerceProductController::class, 'show'])->name('products.show');
            Route::match(['put', 'patch'], 'products/{sku}', [EcommerceProductController::class, 'update'])->name('products.update');
            Route::delete('products/{sku}', [EcommerceProductController::class, 'destroy'])->name('products.destroy');
        });
}
