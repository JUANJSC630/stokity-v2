<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateUnitPriceRoundingRequest;
use App\Models\BusinessSetting;
use App\Models\Tenant;
use App\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;

/**
 * Super-admin-only rounding of the unit price the product form derives
 * from a box price (optional "presentations" module). The business never
 * edits it: the column is not fillable.
 */
class TenantUnitPriceRoundingController extends Controller
{
    public function __construct(private TenantManager $tenants) {}

    public function update(UpdateUnitPriceRoundingRequest $request, Tenant $tenant): RedirectResponse
    {
        $rounding = $request->validated('rounding');

        $this->tenants->runAs($tenant, fn () => BusinessSetting::getSettings()->forceFill(['unit_price_rounding' => $rounding])->save());

        return back()->with('success', $rounding
            ? "Precio por unidad de «{$tenant->name}»: se redondea hacia arriba a múltiplos de {$rounding}."
            : "Precio por unidad de «{$tenant->name}»: sin redondeo.");
    }
}
