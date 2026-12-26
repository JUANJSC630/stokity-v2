<?php

use App\Models\BusinessSetting;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\Tenant;
use App\Tenancy\TenantManager;

it('shares the names of the payment methods of the business, retired ones included, and never those of another', function () {
    $other = Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']);
    app(TenantManager::class)->runAs($other, fn () => PaymentMethod::factory()->create(['code' => 'bold', 'name' => 'Bold ajeno']));

    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    $user = app(TenantManager::class)->runAs($tenant, function () {
        BusinessSetting::factory()->create();
        PaymentMethod::factory()->create(['code' => 'nequi', 'name' => 'Nequi Principal']);
        PaymentMethod::factory()->create(['code' => 'old', 'name' => 'Datáfono viejo'])->delete();

        return adminUser();
    });

    $names = $this->actingAs($user)->get(route('sales.index'))->assertOk()->viewData('page')['props']['paymentMethodNames'];

    expect(collect($names)->all())->toEqual(['nequi' => 'Nequi Principal', 'old' => 'Datáfono viejo']);
});

it('writes the name of the method in the general export, never its code', function () {
    BusinessSetting::factory()->create();
    PaymentMethod::factory()->create(['code' => 'bank_transfer', 'name' => 'Transferencia Bancaria']);
    $admin = adminUser();
    Sale::factory()->create(['branch_id' => $admin->branch_id, 'payment_method' => 'bank_transfer', 'status' => 'completed', 'total' => 1200, 'date' => now()]);

    $csv = $this->actingAs($admin)->get(route('reports.export.excel', ['date_from' => now()->toDateString(), 'date_to' => now()->toDateString()]))->assertOk()->streamedContent();

    expect($csv)->toContain('Transferencia Bancaria')->not->toContain('Bank transfer');
});
