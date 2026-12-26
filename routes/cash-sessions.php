<?php

use App\Http\Controllers\CashSessionController;
use App\Http\Middleware\BranchFilterMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', BranchFilterMiddleware::class])->group(function () {
    Route::get('cash-sessions/current', [CashSessionController::class, 'currentSession'])->name('cash-sessions.current');
    Route::get('cash-sessions', [CashSessionController::class, 'index'])->middleware('can:cash_sessions.view')->name('cash-sessions.index');
    Route::post('cash-sessions', [CashSessionController::class, 'store'])->middleware('can:cash_sessions.open')->name('cash-sessions.store');
    Route::get('cash-sessions/{session}', [CashSessionController::class, 'show'])->middleware('can:cash_sessions.view')->name('cash-sessions.show');
    Route::get('cash-sessions/{session}/close', [CashSessionController::class, 'closeForm'])->name('cash-sessions.close.form');
    Route::post('cash-sessions/{session}/close', [CashSessionController::class, 'close'])->name('cash-sessions.close');
    Route::post('cash-sessions/{session}/movements', [CashSessionController::class, 'addMovement'])->middleware('can:cash_sessions.movements')->name('cash-sessions.movements.store');
});
