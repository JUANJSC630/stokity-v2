<?php

use App\Http\Controllers\ControlledDispensingController;
use Illuminate\Support\Facades\Route;

// Optional "controlled_drugs" module — 404 for any tenant without it (EnsureModuleEnabled), then its own permission.
Route::middleware(['auth', 'verified', 'module:controlled_drugs', 'can:controlled_drugs.view_register'])->group(function () {
    Route::get('/controlled-drugs/register', [ControlledDispensingController::class, 'index'])->name('controlled-drugs.register');
    Route::get('/controlled-drugs/register/export', [ControlledDispensingController::class, 'export'])->name('controlled-drugs.register.export');
});
