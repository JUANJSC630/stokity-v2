<?php

use App\Models\Branch;
use App\Models\Client;
use App\Models\Sale;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->seller = vendedorUser($this->branch);
    $this->seller->update(['name' => 'Laura Pérez']);
    $this->client = Client::factory()->create(['name' => 'Ferretería El Tornillo']);

    $this->sale = Sale::factory()->create([
        'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->seller->id,
        'code' => 'V-777', 'status' => 'completed', 'date' => '2026-12-24 10:00:00',
    ]);
    $this->cancelled = Sale::factory()->create([
        'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->seller->id,
        'code' => 'V-778', 'status' => 'cancelled', 'date' => '2026-12-20 10:00:00',
    ]);
    $this->elsewhere = Sale::factory()->create([
        'branch_id' => Branch::factory()->create()->id, 'client_id' => $this->client->id, 'seller_id' => $this->seller->id,
        'code' => 'V-779', 'status' => 'completed', 'date' => '2026-12-24 10:00:00',
    ]);
});

function foundSales(array $filters): array
{
    return test()->get(route('sales.index', $filters))->assertOk()->viewData('page')['props']['sales']['data'];
}

it('searches as a user restricted to a branch, by seller, client or code', function (string $search) {
    $this->actingAs($this->seller);

    expect(collect(foundSales(['search' => $search]))->pluck('code')->sort()->values()->all())->toBe(['V-777', 'V-778']);
})->with(['seller' => 'Laura', 'client' => 'Tornillo', 'code' => 'V-77']);

it('combines the search with status and dates', function () {
    $this->actingAs(adminUser($this->branch));

    expect(collect(foundSales(['search' => 'Laura', 'status' => 'completed']))->pluck('code')->sort()->values()->all())->toBe(['V-777', 'V-779'])
        ->and(collect(foundSales(['search' => 'Laura', 'status' => 'cancelled', 'date_from' => '2026-12-19', 'date_to' => '2026-12-21']))->pluck('code')->all())->toBe(['V-778'])
        ->and(foundSales(['search' => 'nadie']))->toBe([]);
});

it('shows the seller and the client of what it finds', function () {
    $this->actingAs($this->seller);

    $row = foundSales(['search' => 'V-777'])[0];

    expect($row['seller']['name'])->toBe('Laura Pérez')
        ->and($row['client']['name'])->toBe('Ferretería El Tornillo');
});

it('lists the newest first when searching', function () {
    $this->sale->forceFill(['created_at' => now()->subDay()])->save();
    $this->cancelled->forceFill(['created_at' => now()])->save();
    $this->actingAs($this->seller);

    expect(collect(foundSales(['search' => 'Laura']))->pluck('code')->all())->toBe(['V-778', 'V-777']);
});
