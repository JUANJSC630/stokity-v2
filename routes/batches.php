<?php

use App\Http\Controllers\BatchExpiryController;
use App\Http\Controllers\BatchTraceController;
use App\Http\Controllers\BatchWriteOffController;
use Illuminate\Support\Facades\Route;

// Optional "batches" module, option "expiry_alerts" — 404 for any tenant
// without it (EnsureModuleEnabled), then the batches.view permission.
Route::middleware(['auth', 'verified', 'module:batches.expiry_alerts', 'can:batches.view'])->group(function () {
    Route::get('/batches/expiring', [BatchExpiryController::class, 'index'])->name('batches.expiring');
    Route::get('/batches/expiring/export', [BatchExpiryController::class, 'export'])->name('batches.expiring.export');
    Route::get('/batches/expiring/shelf', [BatchExpiryController::class, 'shelf'])->name('batches.expiring.shelf');
});

// Option "traceability": which sales each lot went into (sales.view is checked in the controller).
Route::middleware(['auth', 'verified', 'module:batches.traceability', 'can:batches.view'])->group(function () {
    Route::get('/batches/trace', [BatchTraceController::class, 'index'])->name('batches.trace');
});

// Option "write_off": take units out of one lot, with a reason and a destination.
Route::middleware(['auth', 'verified', 'module:batches.write_off', 'can:batches.write_off'])->group(function () {
    Route::post('/batches/{batch}/write-off', [BatchWriteOffController::class, 'store'])->name('batches.write-off');
});
