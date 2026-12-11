<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateExpiryThresholdRequest;
use App\Models\ExpiryThreshold;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Super-admin-only rules of a tenant's expiry traffic light (optional
 * "batches" module): the business rule and per-supplier rules with the
 * supplier's return window. The business never sees these settings.
 */
class TenantExpiryThresholdController extends Controller
{
    public function __construct(private TenantManager $tenants) {}

    public function updateBusiness(UpdateExpiryThresholdRequest $request, Tenant $tenant): RedirectResponse
    {
        // The unique index does not stop two NULL supplier rows, so concurrent
        // first saves are serialized on the tenant row instead.
        DB::transaction(function () use ($request, $tenant) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->value('id');
            $this->tenants->runAs($tenant, fn () => ExpiryThreshold::query()->updateOrCreate(
                ['supplier_id' => null],
                $request->safe()->only(['red_days', 'yellow_days']),
            ));
        });

        return back()->with('success', "Semáforo de «{$tenant->name}» actualizado.");
    }

    public function updateSupplier(UpdateExpiryThresholdRequest $request, Tenant $tenant, int $supplier): RedirectResponse
    {
        $name = $this->tenants->runAs($tenant, function () use ($request, $supplier) {
            // Tenant-scoped lookup: a supplier of another business is a 404.
            $model = Supplier::query()->findOrFail($supplier);
            ExpiryThreshold::query()->updateOrCreate(['supplier_id' => $model->id], $request->safe()->only(['red_days', 'yellow_days', 'return_days']));

            return $model->name;
        });

        return back()->with('success', "Regla de «{$name}» guardada.");
    }

    public function destroySupplier(Tenant $tenant, int $supplier): RedirectResponse
    {
        $this->tenants->runAs($tenant, fn () => ExpiryThreshold::query()->where('supplier_id', $supplier)->delete());

        return back()->with('success', 'Regla del proveedor eliminada; vuelve a usar la del negocio.');
    }
}
