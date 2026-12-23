<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\ImpersonationLogController;
use App\Http\Controllers\Admin\SuperAdminController;
use App\Http\Controllers\Admin\TenantApiKeyController;
use App\Http\Controllers\Admin\TenantController;
use App\Http\Controllers\Admin\TenantEinvoicingController;
use App\Http\Controllers\Admin\TenantExpiryThresholdController;
use App\Http\Controllers\Admin\TenantFeatureController;
use App\Http\Controllers\Admin\TenantRoleController;
use App\Http\Controllers\Admin\TenantUnitPriceRoundingController;
use App\Http\Controllers\MunicipalityController;
use Illuminate\Support\Facades\Route;

// Platform owner panel — manages every tenant. Restricted to super_admin.
Route::middleware(['auth', 'super_admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::redirect('/', '/admin/tenants');

    Route::get('tenants', [TenantController::class, 'index'])->name('tenants.index');
    Route::get('tenants/create', [TenantController::class, 'create'])->name('tenants.create');
    Route::post('tenants', [TenantController::class, 'store'])->name('tenants.store');
    Route::get('tenants/archived', [TenantController::class, 'archivedIndex'])->name('tenants.archived');
    Route::post('tenants/{tenant}/restore', [TenantController::class, 'restore'])->name('tenants.restore');
    Route::get('tenants/{tenant}', [TenantController::class, 'show'])->name('tenants.show');
    Route::put('tenants/{tenant}', [TenantController::class, 'update'])->name('tenants.update');
    Route::post('tenants/{tenant}/suspend', [TenantController::class, 'suspend'])->name('tenants.suspend');
    Route::post('tenants/{tenant}/activate', [TenantController::class, 'activate'])->name('tenants.activate');
    Route::post('tenants/{tenant}/users/{user}/reset-password', [TenantController::class, 'resetUserPassword'])->name('tenants.users.reset-password');
    Route::post('tenants/{tenant}/users/{user}/impersonate', [TenantController::class, 'impersonate'])
        ->name('tenants.users.impersonate');
    Route::delete('tenants/{tenant}', [TenantController::class, 'destroy'])->name('tenants.destroy');

    // Bloque 7.2 of ROLES_PERMISSIONS_PLAN.md — edit any tenant's roles
    // without impersonating its admin just to reach /settings/roles.
    Route::get('tenants/{tenant}/roles', [TenantRoleController::class, 'index'])->name('tenants.roles.index');
    Route::get('tenants/{tenant}/roles/create', [TenantRoleController::class, 'create'])->name('tenants.roles.create');
    Route::post('tenants/{tenant}/roles', [TenantRoleController::class, 'store'])->name('tenants.roles.store');
    Route::get('tenants/{tenant}/roles/{role}/edit', [TenantRoleController::class, 'edit'])->name('tenants.roles.edit');
    Route::put('tenants/{tenant}/roles/{role}', [TenantRoleController::class, 'update'])->name('tenants.roles.update');
    Route::delete('tenants/{tenant}/roles/{role}', [TenantRoleController::class, 'destroy'])->name('tenants.roles.destroy');

    // Storefront API keys (LU_ACCESORIOS_STOREFRONT_PLAN.md / ECOMMERCE_API_PLAN.md).
    Route::post('tenants/{tenant}/api-keys', [TenantApiKeyController::class, 'store'])->name('tenants.api-keys.store');
    Route::put('tenants/{tenant}/web-store', [TenantApiKeyController::class, 'toggleWebStore'])->name('tenants.web-store.toggle');
    Route::delete('tenants/{tenant}/api-keys/{apiKey}', [TenantApiKeyController::class, 'destroy'])->name('tenants.api-keys.destroy');

    // Optional module catalog (App\Enums\FeatureModule) — super admin only.
    Route::put('tenants/{tenant}/features', [TenantFeatureController::class, 'update'])->name('tenants.features.update');
    Route::post('tenants/{tenant}/features/profile', [TenantFeatureController::class, 'applyProfile'])->name('tenants.features.profile');
    Route::put('tenants/{tenant}/expiry-thresholds', [TenantExpiryThresholdController::class, 'updateBusiness'])->name('tenants.expiry-thresholds.business');
    Route::put('tenants/{tenant}/expiry-thresholds/suppliers/{supplier}', [TenantExpiryThresholdController::class, 'updateSupplier'])->whereNumber('supplier')->name('tenants.expiry-thresholds.supplier');
    Route::delete('tenants/{tenant}/expiry-thresholds/suppliers/{supplier}', [TenantExpiryThresholdController::class, 'destroySupplier'])->whereNumber('supplier')->name('tenants.expiry-thresholds.supplier.destroy');
    Route::get('einvoicing/municipalities', [MunicipalityController::class, 'index'])->name('einvoicing.municipalities');
    Route::get('tenants/{tenant}/einvoicing', [TenantEinvoicingController::class, 'show'])->name('tenants.einvoicing.show');
    Route::put('tenants/{tenant}/einvoicing', [TenantEinvoicingController::class, 'update'])->name('tenants.einvoicing.update');
    Route::post('tenants/{tenant}/einvoicing/test', [TenantEinvoicingController::class, 'test'])->name('tenants.einvoicing.test');
    Route::post('tenants/{tenant}/einvoicing/ranges', [TenantEinvoicingController::class, 'syncRanges'])->name('tenants.einvoicing.ranges');
    Route::put('tenants/{tenant}/einvoicing/branches', [TenantEinvoicingController::class, 'updateBranches'])->name('tenants.einvoicing.branches');
    Route::put('tenants/{tenant}/unit-price-rounding', [TenantUnitPriceRoundingController::class, 'update'])->name('tenants.unit-price-rounding');

    Route::get('impersonations', [ImpersonationLogController::class, 'index'])->name('impersonations.index');

    Route::get('super-admins', [SuperAdminController::class, 'index'])->name('super-admins.index');
    Route::get('super-admins/create', [SuperAdminController::class, 'create'])->name('super-admins.create');
    Route::post('super-admins', [SuperAdminController::class, 'store'])->name('super-admins.store');
    Route::post('super-admins/{user}/toggle-status', [SuperAdminController::class, 'toggleStatus'])->name('super-admins.toggle-status');

    // Super-admin's own account (password) — inside /admin so IdentifyTenant allows it.
    Route::get('account', [AccountController::class, 'edit'])->name('account.edit');
    Route::put('account/password', [AccountController::class, 'updatePassword'])->name('account.password.update');
});
