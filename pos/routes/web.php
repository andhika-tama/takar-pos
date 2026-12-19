<?php

use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\SyncSalesController;
use App\Http\Controllers\Api\TillSnapshotController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\DataController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ReceiptController;
use App\Livewire\Categories;
use App\Livewire\Dashboard;
use App\Livewire\DayClosing;
use App\Livewire\Products;
use App\Livewire\Promos;
use App\Livewire\RejectedSales;
use App\Livewire\Reports\Omzet;
use App\Livewire\Restock;
use App\Livewire\Sales\Index as SalesIndex;
use App\Livewire\Sales\Show as SalesShow;
use App\Livewire\Settings;
use App\Livewire\Staff;
use App\Livewire\Stock\Adjustments;
use App\Livewire\Stock\Movements;
use App\Livewire\Stock\Receipts;
use App\Livewire\StockCount;
use App\Livewire\StockGaps;
use App\Livewire\SupplierOrders;
use App\Livewire\Suppliers;
use Illuminate\Support\Facades\Route;

// Every route must also be listed in tests/Feature/RoleMatrixTest.php.

// OFF-1, OFF-7: public, so the service worker (public/sw.js) can keep it and show it for any page opened offline.
Route::view('/offline', 'offline')->name('offline');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::livewire('/', Dashboard::class)->name('home'); // Owner only; a Kasir is redirected to the till inside

    Route::get('/pos', PosController::class)->name('pos');
    Route::post('/pos/checkout', CheckoutController::class)->name('pos.checkout');
    Route::get('/api/till/snapshot', TillSnapshotController::class)->name('api.till.snapshot');
    Route::post('/api/devices', [DeviceController::class, 'store'])->name('api.devices.store');
    Route::post('/api/sync/sales', SyncSalesController::class)->name('api.sync.sales');
    Route::get('/sales/{sale}/receipt', [ReceiptController::class, 'show'])->name('sales.receipt');
    Route::livewire('/closing', DayClosing::class)->name('closing'); // Owner and Kasir; Owner-only actions check inside

    Route::middleware('can:owner')->group(function () {
        Route::livewire('/sales', SalesIndex::class)->name('sales.index');
        Route::livewire('/sales/rejected', RejectedSales::class)->name('sales.rejected');
        Route::livewire('/sales/{sale}', SalesShow::class)->name('sales.show');
        Route::livewire('/staff', Staff::class)->name('staff');
        Route::livewire('/products', Products::class)->name('products');
        Route::livewire('/categories', Categories::class)->name('categories');
        Route::livewire('/suppliers', Suppliers::class)->name('suppliers');
        Route::livewire('/promos', Promos::class)->name('promos');
        Route::livewire('/settings', Settings::class)->name('settings');
        Route::livewire('/stock/receipts', Receipts::class)->name('stock.receipts');
        Route::livewire('/stock/adjustments', Adjustments::class)->name('stock.adjustments');
        Route::livewire('/stock/counts', StockCount::class)->name('stock.counts');
        Route::livewire('/stock/gaps', StockGaps::class)->name('stock.gaps');
        Route::livewire('/stock/movements', Movements::class)->name('stock.movements');
        Route::livewire('/reports/omzet', Omzet::class)->name('reports.omzet');
        Route::livewire('/restock', Restock::class)->name('restock');
        Route::livewire('/restock/orders', SupplierOrders::class)->name('restock.orders');
        Route::get('/exports/sales', [ExportController::class, 'sales'])->name('exports.sales');
        Route::get('/exports/stock', [ExportController::class, 'stock'])->name('exports.stock');
        Route::get('/data', [DataController::class, 'index'])->name('data');
        Route::get('/data/backup/latest', [DataController::class, 'latestBackup'])->name('data.backup');
        Route::get('/data/csv', [DataController::class, 'csv'])->name('data.csv');
    });
});
