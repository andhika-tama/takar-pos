<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ReceiptController;
use App\Livewire\Categories;
use App\Livewire\DayClosing;
use App\Livewire\Products;
use App\Livewire\Sales\Index as SalesIndex;
use App\Livewire\Sales\Show as SalesShow;
use App\Livewire\Settings;
use App\Livewire\Staff;
use App\Livewire\Stock\Adjustments;
use App\Livewire\Stock\Movements;
use App\Livewire\Stock\Receipts;
use App\Livewire\Suppliers;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

// Every route must also be listed in tests/Feature/RoleMatrixTest.php.

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // A Kasir's home is the till.
    Route::get('/', fn () => Gate::allows('owner') ? view('home') : to_route('pos'))->name('home');

    Route::view('/pos', 'pos')->name('pos');
    Route::post('/pos/checkout', CheckoutController::class)->name('pos.checkout');
    Route::get('/sales/{sale}/receipt', [ReceiptController::class, 'show'])->name('sales.receipt');
    Route::livewire('/closing', DayClosing::class)->name('closing'); // Owner and Kasir; Owner-only actions check inside

    Route::middleware('can:owner')->group(function () {
        Route::livewire('/sales', SalesIndex::class)->name('sales.index');
        Route::livewire('/sales/{sale}', SalesShow::class)->name('sales.show');
        Route::livewire('/staff', Staff::class)->name('staff');
        Route::livewire('/products', Products::class)->name('products');
        Route::livewire('/categories', Categories::class)->name('categories');
        Route::livewire('/suppliers', Suppliers::class)->name('suppliers');
        Route::livewire('/settings', Settings::class)->name('settings');
        Route::livewire('/stock/receipts', Receipts::class)->name('stock.receipts');
        Route::livewire('/stock/adjustments', Adjustments::class)->name('stock.adjustments');
        Route::livewire('/stock/movements', Movements::class)->name('stock.movements');
    });
});
