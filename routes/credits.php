<?php

use App\Http\Controllers\CreditSaleController;
use App\Http\Middleware\BranchFilterMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'module:credits', BranchFilterMiddleware::class])->group(function () {
    Route::get('credits', [CreditSaleController::class, 'index'])->middleware('can:credits.view')->name('credits.index');
    Route::get('credits/create', [CreditSaleController::class, 'create'])->middleware('can:credits.create')->name('credits.create');
    Route::post('credits', [CreditSaleController::class, 'store'])->middleware('can:credits.create')->name('credits.store');
    Route::get('credits/receivables', [CreditSaleController::class, 'receivables'])->middleware('can:credits.view_receivables')->name('credits.receivables');
    Route::get('credits/overdue-count', [CreditSaleController::class, 'overdueCount'])->middleware('can:credits.view')->name('credits.overdue-count');
    Route::get('credits/{credit}', [CreditSaleController::class, 'show'])->middleware('can:credits.view')->name('credits.show');
    Route::patch('credits/{credit}/installments', [CreditSaleController::class, 'updateInstallments'])->middleware('can:credits.update')->name('credits.installments.update');
    Route::post('credits/{credit}/payments', [CreditSaleController::class, 'addPayment'])->middleware('can:credits.register_payment')->name('credits.payments.store');
    Route::post('credits/{credit}/cancel', [CreditSaleController::class, 'cancel'])->middleware('can:credits.cancel')->name('credits.cancel');
});
