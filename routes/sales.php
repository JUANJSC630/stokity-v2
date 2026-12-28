<?php

use App\Http\Controllers\PosController;
use App\Http\Controllers\PosDrugSheetController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SaleReturnController;
use App\Http\Middleware\BranchFilterMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', BranchFilterMiddleware::class])->group(function () {
    Route::get('pos', [PosController::class, 'index'])->middleware('can:pos.access')->name('pos.index');
    Route::get('pos/products/{product}/drug-sheet', PosDrugSheetController::class)->middleware(['can:pos.access', 'module:drug_info', 'throttle:240,1'])->name('pos.drug-sheet');

    Route::get('sales', [SaleController::class, 'index'])->middleware('can:sales.view')->name('sales.index');
    Route::get('sales/create', [SaleController::class, 'create'])->middleware('can:sales.create')->name('sales.create');
    Route::post('sales', [SaleController::class, 'store'])->middleware('can:sales.create')->name('sales.store');
    Route::get('sales/pending', [SaleController::class, 'pendingForBranch'])->middleware('can:sales.manage_pending')->name('sales.pending');

    // Ventas eliminadas — solo administradores
    Route::middleware('can:sales.view_deleted')->group(function () {
        Route::get('sales/deleted', [SaleController::class, 'deletedIndex'])->name('sales.deleted.index');
        Route::get('sales/deleted/{id}', [SaleController::class, 'deletedShow'])->name('sales.deleted.show');
    });

    Route::get('sales/{sale}', [SaleController::class, 'show'])->middleware('can:sales.view')->name('sales.show');
    Route::get('sales/{sale}/edit', [SaleController::class, 'edit'])->name('sales.edit');
    Route::put('sales/{sale}', [SaleController::class, 'update'])->name('sales.update');
    Route::delete('sales/{sale}', [SaleController::class, 'destroy'])->name('sales.destroy');
    Route::post('sales/{sale}/complete', [SaleController::class, 'completePending'])->middleware('can:sales.manage_pending')->name('sales.complete');
    Route::patch('sales/{sale}/pending', [SaleController::class, 'updatePending'])->middleware('can:sales.manage_pending')->name('sales.pending.update');
    Route::delete('sales/{sale}/pending', [SaleController::class, 'destroyPending'])->middleware('can:sales.manage_pending')->name('sales.pending.destroy');
    Route::post('/sales/{sale}/returns', [SaleReturnController::class, 'store'])->middleware('can:sales.refund')->name('sales.returns.store');
});
