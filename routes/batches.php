<?php

use App\Http\Controllers\BatchExpiryController;
use Illuminate\Support\Facades\Route;

// Optional "batches" module, option "expiry_alerts" — 404 for any tenant
// without it (EnsureModuleEnabled), then the batches.view permission.
Route::middleware(['auth', 'verified', 'module:batches.expiry_alerts', 'can:batches.view'])->group(function () {
    Route::get('/batches/expiring', [BatchExpiryController::class, 'index'])->name('batches.expiring');
    Route::get('/batches/expiring/export', [BatchExpiryController::class, 'export'])->name('batches.expiring.export');
    Route::get('/batches/expiring/shelf', [BatchExpiryController::class, 'shelf'])->name('batches.expiring.shelf');
});
