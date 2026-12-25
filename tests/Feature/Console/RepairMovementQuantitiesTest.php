<?php

use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    $product = Product::factory()->create();
    $movement = fn (string $type, int $quantity, int $previous, int $new) => StockMovement::factory()->create([
        'product_id' => $product->id, 'branch_id' => $product->branch_id, 'type' => $type,
        'quantity' => $quantity, 'previous_stock' => $previous, 'new_stock' => $new,
    ]);

    $this->clampedOut = $movement('out', 999, 58, 0);
    $this->emptyWriteOff = $movement('write_off', 1, 0, 0);
    $this->adjustment = $movement('adjustment', 59, 60, 59);
    $this->healthy = $movement('ingreso', 5, 10, 15);
});

function storedQuantities(): array
{
    return [
        test()->clampedOut->fresh()->quantity,
        test()->emptyWriteOff->fresh()->quantity,
        test()->adjustment->fresh()->quantity,
        test()->healthy->fresh()->quantity,
    ];
}

it('only reports the wrong rows with --dry-run', function () {
    Artisan::call('stock:repair-movement-quantities', ['--dry-run' => true]);

    expect(Artisan::output())->toContain('Movimientos por corregir: 3')
        ->and(storedQuantities())->toBe([999, 1, 59, 5]);
});

it('recalculates the quantity from the stock before and after, and is safe to run twice', function () {
    $updatedAt = $this->clampedOut->updated_at;
    $this->travel(1)->hour();

    Artisan::call('stock:repair-movement-quantities');
    expect(Artisan::output())->toContain('Movimientos corregidos: 3')
        ->and(storedQuantities())->toBe([58, 0, 1, 5])
        ->and($this->clampedOut->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();

    Artisan::call('stock:repair-movement-quantities');
    expect(Artisan::output())->toContain('Movimientos corregidos: 0');
});

it('repairs one business only with --tenant', function () {
    Artisan::call('stock:repair-movement-quantities', ['--tenant' => $this->clampedOut->tenant_id + 1000]);

    expect(storedQuantities())->toBe([999, 1, 59, 5]);
});
