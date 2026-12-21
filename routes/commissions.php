<?php

use App\Http\Controllers\CommissionController;
use Illuminate\Support\Facades\Route;

// Optional "commissions" module — 404 for any tenant without it (EnsureModuleEnabled). Who may see whose
// is decided in the controller: commissions.view for everyone's, commissions.view_own for one's own.
Route::middleware(['auth', 'verified', 'module:commissions'])->group(function () {
    Route::get('/commissions', [CommissionController::class, 'index'])->name('commissions.index');
});
