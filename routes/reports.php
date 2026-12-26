<?php

use App\Http\Controllers\ReportController;
use App\Http\Middleware\BranchFilterMiddleware;
use Illuminate\Support\Facades\Route;

// Los reportes son para administradores y encargados (coincide con el sidebar).
Route::middleware(['auth', 'verified', BranchFilterMiddleware::class, 'can:reports.view'])->group(function () {
    // Rutas principales de reportes
    Route::prefix('reports')->name('reports.')->group(function () {
        // Dashboard principal de reportes
        Route::get('/', [ReportController::class, 'index'])->name('index');

        // Reporte detallado de ventas
        Route::get('/sales-detail', [ReportController::class, 'salesDetail'])->middleware('can:reports.sales_detail.view')->name('sales-detail');
        Route::get('/sales-detail/export/pdf', [ReportController::class, 'exportSalesDetailPdf'])->middleware(['can:reports.sales_detail.view', 'can:reports.export'])->name('sales-detail.export.pdf');
        Route::get('/sales-detail/export/excel', [ReportController::class, 'exportSalesDetailExcel'])->middleware(['can:reports.sales_detail.view', 'can:reports.export'])->name('sales-detail.export.excel');

        // Reporte de productos
        Route::get('/products', [ReportController::class, 'productsReport'])->middleware('can:reports.products.view')->name('products');
        Route::get('/products/export/pdf', [ReportController::class, 'exportProductsPdf'])->middleware(['can:reports.products.view', 'can:reports.export'])->name('products.export.pdf');
        Route::get('/products/export/excel', [ReportController::class, 'exportProductsExcel'])->middleware(['can:reports.products.view', 'can:reports.export'])->name('products.export.excel');

        // Reporte de vendedores
        Route::get('/sellers', [ReportController::class, 'sellersReport'])->middleware('can:reports.sellers.view')->name('sellers');
        Route::get('/sellers/export/pdf', [ReportController::class, 'exportSellersPdf'])->middleware(['can:reports.sellers.view', 'can:reports.export'])->name('sellers.export.pdf');
        Route::get('/sellers/export/excel', [ReportController::class, 'exportSellersExcel'])->middleware(['can:reports.sellers.view', 'can:reports.export'])->name('sellers.export.excel');

        // Reporte de sucursales. El sidebar solo se lo muestra al administrador,
        // pero por URL el encargado ya entraba: se deja como está para no quitarle
        // acceso a nadie en producción. Se vuelve configurable en PR-4 con el
        // permiso reports.branches.view.
        Route::get('/branches', [ReportController::class, 'branchesReport'])->name('branches');
        Route::get('/branches/export/pdf', [ReportController::class, 'exportBranchesPdf'])->middleware('can:reports.export')->name('branches.export.pdf');
        Route::get('/branches/export/excel', [ReportController::class, 'exportBranchesExcel'])->middleware('can:reports.export')->name('branches.export.excel');

        // Balance de caja por sucursal
        Route::get('/cash-balance', [ReportController::class, 'cashBalance'])->middleware('can:reports.cash_balance.view')->name('cash-balance');

        // Efectivo cobrado sin una caja abierta
        Route::get('/cash-outside', [ReportController::class, 'cashOutside'])->middleware('can:reports.cash_balance.view')->name('cash-outside');

        // Reporte de devoluciones
        Route::get('/returns', [ReportController::class, 'returnsReport'])->middleware('can:reports.returns.view')->name('returns');
        Route::get('/returns/export/pdf', [ReportController::class, 'exportReturnsPdf'])->middleware(['can:reports.returns.view', 'can:reports.export'])->name('returns.export.pdf');
        Route::get('/returns/export/excel', [ReportController::class, 'exportReturnsExcel'])->middleware(['can:reports.returns.view', 'can:reports.export'])->name('returns.export.excel');

        // Exportación general de reportes (mantener compatibilidad)
        Route::get('/export/pdf', [ReportController::class, 'exportPdf'])->middleware('can:reports.export')->name('export.pdf');
        Route::get('/export/excel', [ReportController::class, 'exportExcel'])->middleware('can:reports.export')->name('export.excel');
    });
});
