<?php

use App\Http\Controllers\ElectronicInvoiceController;
use Illuminate\Support\Facades\Route;

// Optional "einvoicing" module — 404 for any tenant without it (EnsureModuleEnabled), plus the permission.
Route::middleware(['auth', 'verified', 'module:einvoicing', 'can:einvoicing.issue'])->group(function () {
    Route::post('/sales/{sale}/electronic-invoice', [ElectronicInvoiceController::class, 'store'])->name('einvoicing.sales.store');
});
