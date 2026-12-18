<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\Sale;
use Inertia\Testing\AssertableInertia;

/**
 * «Ventas recientes» lists sales by their date, so a sale registered later with an
 * earlier date does not jump ahead of the latest ones.
 */
it('lists the recent sales by their date, newest first', function () {
    $branch = Branch::factory()->create();
    $admin = adminUser($branch);
    $client = Client::factory()->create();
    BusinessSetting::factory()->create();

    $attributes = ['branch_id' => $branch->id, 'client_id' => $client->id, 'seller_id' => $admin->id, 'status' => 'completed', 'total' => 1000, 'net' => 1000];
    $today = Sale::factory()->create($attributes + ['code' => 'HOY', 'date' => now()]);
    $backdated = Sale::factory()->create($attributes + ['code' => 'ATRASADA', 'date' => now()->subDays(10)]);
    $yesterday = Sale::factory()->create($attributes + ['code' => 'AYER', 'date' => now()->subDay()]);

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('recentSales', fn ($sales) => collect($sales)->pluck('id')->take(3)->all() === [$today->id, $yesterday->id, $backdated->id]));
});
