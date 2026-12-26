<?php

use App\Http\Controllers\ClientController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::resource('clients', ClientController::class)
        ->middlewareFor(['index', 'show'], 'can:clients.view')
        ->middlewareFor(['create', 'store'], 'can:clients.create')
        ->middlewareFor(['edit', 'update'], 'can:clients.update')
        ->middlewareFor('destroy', 'can:clients.delete');
});
