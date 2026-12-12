<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use App\Models\StockMovement;

/**
 * Deleting (cancelling) a sale puts back in stock only what the customer
 * still holds: units already returned came back with their return.
 */
beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);

    BusinessSetting::factory()->create();
    PaymentMethod::factory()->create(['code' => 'cash']);

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => Category::factory()->create()->id,
        'sale_price' => 1000,
        'stock' => 10,
        'tax' => 0,
    ]);

    $this->sale = Sale::factory()->create([
        'branch_id' => $this->branch->id,
        'client_id' => Client::factory()->create()->id,
        'seller_id' => $this->admin->id,
        'status' => 'completed',
        'payment_method' => 'cash',
        'net' => 5000,
        'tax' => 0,
        'total' => 5000,
        'amount_paid' => 5000,
        'change_amount' => 0,
        'date' => now(),
    ]);
});

function soldLine(Sale $sale, Product $product, int $quantity): void
{
    SaleProduct::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => $quantity, 'price' => 1000, 'subtotal' => $quantity * 1000]);
}

function returnedUnits(Sale $sale, Product $product, int $quantity): void
{
    $return = SaleReturn::create(['sale_id' => $sale->id, 'user_id' => null, 'reason' => 'test']);
    SaleReturnProduct::create(['sale_return_id' => $return->id, 'product_id' => $product->id, 'quantity' => $quantity, 'effective_price' => 1000]);
}

it('puts back the whole sale when nothing was returned', function () {
    soldLine($this->sale, $this->product, 5);

    $this->actingAs($this->admin)->delete(route('sales.destroy', $this->sale))->assertRedirect();

    expect($this->product->fresh()->stock)->toBe(15);
});

it('puts back only what was not returned yet', function () {
    soldLine($this->sale, $this->product, 5);
    returnedUnits($this->sale, $this->product, 2);

    $this->actingAs($this->admin)->delete(route('sales.destroy', $this->sale))->assertRedirect();

    expect($this->product->fresh()->stock)->toBe(13)
        ->and(StockMovement::where('reference', $this->sale->code)->latest('id')->value('quantity'))->toBe(3);
});

it('records no stock movement for a sale returned in full', function () {
    soldLine($this->sale, $this->product, 5);
    returnedUnits($this->sale, $this->product, 2);
    returnedUnits($this->sale, $this->product, 3);

    $this->actingAs($this->admin)->delete(route('sales.destroy', $this->sale))->assertRedirect();

    expect($this->product->fresh()->stock)->toBe(10)
        ->and(StockMovement::where('reference', $this->sale->code)->count())->toBe(0)
        ->and(Sale::withTrashed()->find($this->sale->id)->trashed())->toBeTrue();
});
