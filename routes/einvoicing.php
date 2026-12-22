<?php

use App\Http\Controllers\ElectronicDocumentController;
use App\Http\Controllers\ElectronicDocumentFileController;
use App\Http\Controllers\ElectronicInvoiceController;
use App\Http\Controllers\MunicipalityController;
use App\Http\Controllers\SaleReturnController;
use Illuminate\Support\Facades\Route;

// Optional "einvoicing" module — 404 for any tenant without it (EnsureModuleEnabled), plus the permission.
Route::middleware(['auth', 'verified', 'module:einvoicing', 'can:einvoicing.issue'])->group(function () {
    Route::post('/sales/{sale}/electronic-invoice', [ElectronicInvoiceController::class, 'store'])->name('einvoicing.sales.store');
    Route::post('/sales/{sale}/returns/{saleReturn}/electronic-credit-note', [SaleReturnController::class, 'creditNote'])->name('einvoicing.returns.store');
});

Route::middleware(['auth', 'verified', 'module:einvoicing', 'can:einvoicing.view'])->group(function () {
    Route::get('/einvoicing', [ElectronicDocumentController::class, 'index'])->name('einvoicing.index');
});

// The files of a validated document and its e-mail. The controller decides who may take them (the issuers and the
// readers of the list, within their branch).
Route::middleware(['auth', 'verified', 'module:einvoicing'])->prefix('einvoicing/documents/{document}')->group(function () {
    Route::get('pdf', [ElectronicDocumentFileController::class, 'pdf'])->name('einvoicing.documents.pdf');
    Route::get('xml', [ElectronicDocumentFileController::class, 'xml'])->name('einvoicing.documents.xml');
    Route::post('email', [ElectronicDocumentFileController::class, 'email'])->name('einvoicing.documents.email');
});

// Read-only list of municipalities for the customer form; no permission beyond being logged in to a business with the module.
Route::middleware(['auth', 'verified', 'module:einvoicing'])->group(function () {
    Route::get('/einvoicing/municipalities', [MunicipalityController::class, 'index'])->name('einvoicing.municipalities');
});
