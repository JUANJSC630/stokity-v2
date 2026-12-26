<?php

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => Category::factory()->create()->id,
        'stock' => 58,
        'tax' => 0,
    ]);
});

function recordManualMovement(string $type, int $quantity): TestResponse
{
    return test()->actingAs(test()->admin)->post(route('stock-movements.store'), [
        'product_id' => test()->product->id,
        'type' => $type,
        'quantity' => $quantity,
        'movement_date' => now()->format('Y-m-d H:i'),
    ]);
}

it('rejects a withdrawal above the stock and records nothing', function (string $type) {
    recordManualMovement($type, 999)
        ->assertSessionHasErrors(['quantity' => 'No puedes retirar 999 unidades: solo hay 58 en stock.']);

    expect($this->product->fresh()->stock)->toBe(58)
        ->and(StockMovement::count())->toBe(0);
})->with(['out', 'write_off', 'supplier_return']);

it('rejects a withdrawal of one unit with the stock at zero', function (string $type) {
    $this->product->update(['stock' => 0]);

    recordManualMovement($type, 1)->assertSessionHasErrors(['quantity' => 'No puedes retirar unidades: el producto no tiene stock.']);

    expect(StockMovement::count())->toBe(0);
})->with(['out', 'write_off', 'supplier_return']);

it('answers 422 to a JSON withdrawal above the stock', function () {
    $this->actingAs($this->admin)->postJson(route('stock-movements.store'), [
        'product_id' => $this->product->id,
        'type' => 'out',
        'quantity' => 59,
        'movement_date' => now()->format('Y-m-d H:i'),
    ])->assertUnprocessable()->assertJsonValidationErrors('quantity');
});

it('lets a withdrawal take the whole stock', function (string $type) {
    recordManualMovement($type, 58)->assertSessionHasNoErrors();

    $movement = StockMovement::sole();
    expect($this->product->fresh()->stock)->toBe(0)
        ->and($movement->quantity)->toBe(58)
        ->and($movement->new_stock)->toBe(0);
})->with(['out', 'write_off', 'supplier_return']);

it('stores what an adjustment changed, not the counted stock', function (int $counted, int $quantity) {
    recordManualMovement('adjustment', $counted)->assertSessionHasNoErrors();

    $movement = StockMovement::sole();
    expect($this->product->fresh()->stock)->toBe($counted)
        ->and($movement->quantity)->toBe($quantity)
        ->and($movement->previous_stock)->toBe(58)
        ->and($movement->new_stock)->toBe($counted);
})->with([
    'one missing' => [57, 1],
    'two found' => [60, 2],
    'nothing left' => [0, 58],
    'count matches' => [58, 0],
]);

it('keeps every manual quantity equal to the change in stock', function () {
    recordManualMovement('ingreso', 2);
    recordManualMovement('out', 3);
    recordManualMovement('write_off', 4);
    recordManualMovement('out', 999);
    recordManualMovement('adjustment', 50);

    expect((int) StockMovement::whereIn('type', ['out', 'write_off', 'supplier_return'])->sum('quantity'))->toBe(7)
        ->and(StockMovement::get()->every(fn (StockMovement $m) => $m->quantity === abs($m->new_stock - $m->previous_stock)))->toBeTrue()
        ->and($this->product->fresh()->stock)->toBe(50);
});

it('rejects subtracting more than the stock from the product stock endpoint', function () {
    $this->actingAs($this->admin)
        ->post(route('products.update-stock', $this->product), ['stock' => 59, 'operation' => 'subtract'])
        ->assertSessionHasErrors('stock');

    expect($this->product->fresh()->stock)->toBe(58)->and(StockMovement::count())->toBe(0);
});
