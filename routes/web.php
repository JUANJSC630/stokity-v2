<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('welcome');
})->name('home');

Route::middleware('auth')->group(function () {
    // Reachable by the impersonated tenant user, so it lives outside the
    // super_admin-gated /admin group (see App\Http\Controllers\ImpersonationController).
    Route::post('stop-impersonating', [\App\Http\Controllers\ImpersonationController::class, 'stop'])
        ->name('impersonation.stop');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');

    // Rutas para las páginas del sidebar - La ruta de usuarios está definida en users.php

    // Categories routes are defined in categories.php file
    // Products routes are defined in products.php file

    // Clients routes are defined in clients.php file

});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
require __DIR__.'/branches.php';
require __DIR__.'/users.php';
require __DIR__.'/categories.php';
require __DIR__.'/products.php';
require __DIR__.'/clients.php';
require __DIR__.'/sales.php';
require __DIR__.'/reports.php';
require __DIR__.'/stock-movements.php';
require __DIR__.'/payment-methods.php';
require __DIR__.'/printing.php';
require __DIR__.'/cash-sessions.php';
require __DIR__.'/suppliers.php';
require __DIR__.'/finances.php';
require __DIR__.'/credits.php';
require __DIR__.'/wholesale.php';
require __DIR__.'/batches.php';
require __DIR__.'/controlled-drugs.php';
require __DIR__.'/commissions.php';
require __DIR__.'/einvoicing.php';
