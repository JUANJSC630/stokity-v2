<?php

use App\Http\Controllers\PaymentMethodController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::resource('payment-methods', PaymentMethodController::class)->only(['index'])->middleware('can:payment_methods.view');
    Route::resource('payment-methods', PaymentMethodController::class)->only(['create', 'store'])->middleware('can:payment_methods.create');
    Route::resource('payment-methods', PaymentMethodController::class)->only(['destroy'])->middleware('can:payment_methods.delete');

    Route::middleware('can:payment_methods.update')->group(function () {
        Route::resource('payment-methods', PaymentMethodController::class)->only(['edit', 'update']);
        Route::patch('payment-methods/{paymentMethod}/toggle', [PaymentMethodController::class, 'toggleActive'])->name('payment-methods.toggle');
        Route::post('payment-methods/reorder', [PaymentMethodController::class, 'reorder'])->name('payment-methods.reorder');
    });
});

// API route for getting active payment methods (auth required for this route)
Route::middleware('auth')->get('api/payment-methods/active', [PaymentMethodController::class, 'getActive'])->name('api.payment-methods.active');
