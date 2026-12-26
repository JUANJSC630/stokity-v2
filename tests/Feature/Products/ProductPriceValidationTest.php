<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->category = Category::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => $this->category->id,
        'sale_price' => 54000, 'purchase_price' => 1000, 'stock' => 10, 'tax' => 0, 'status' => true, 'type' => 'producto',
    ]);
});

function priceUpdatePayload(array $override = []): array
{
    $product = test()->product;

    return array_merge([
        'name' => $product->name, 'code' => $product->code, 'sale_price' => 54000, 'tax' => 0,
        'category_id' => $product->category_id, 'min_stock' => 0, 'branch_id' => $product->branch_id,
    ], $override);
}

function priceCreatePayload(array $override = []): array
{
    return array_merge([
        'name' => 'Nuevo artículo', 'code' => 'NEW-PRICE-1', 'sale_price' => 5000, 'tax' => 0, 'stock' => 1,
        'category_id' => test()->category->id, 'min_stock' => 0, 'branch_id' => test()->branch->id,
    ], $override);
}

describe('sale price must be greater than 0', function () {
    it('rejects editing a fixed-price product to a price of 0', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 0]))
            ->assertSessionHasErrors(['sale_price' => 'El precio de venta debe ser mayor que 0.']);

        expect((float) $this->product->fresh()->sale_price)->toBe(54000.0);
    });

    it('rejects creating a fixed-price product with a price of 0', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload(['sale_price' => 0]))
            ->assertSessionHasErrors('sale_price');

        expect(Product::where('code', 'NEW-PRICE-1')->exists())->toBeFalse();
    });

    it('rejects a fixed-price service with a price of 0', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload([
            'type' => 'servicio', 'variable_price' => false, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');
    });

    it('rejects an empty, blank or non numeric price', function (mixed $value) {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => $value]))
            ->assertSessionHasErrors('sale_price');
    })->with(['empty string' => [''], 'null' => [null], 'spaces' => ['   '], 'text' => ['abc'], 'negative' => [-5]]);

    it('still lets a variable-price service have a base price of 0', function () {
        $service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'type' => 'servicio',
            'variable_price' => true, 'sale_price' => 30000, 'purchase_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true,
        ]);

        $this->actingAs($this->admin)->put(route('products.update', $service), priceUpdatePayload([
            'name' => $service->name, 'code' => $service->code, 'type' => 'servicio', 'variable_price' => true, 'sale_price' => 0,
        ]))->assertSessionHasNoErrors();

        expect((float) $service->fresh()->sale_price)->toBe(0.0);
    });

    it('lets a variable-price service be created with a base price of 0', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload([
            'type' => 'servicio', 'variable_price' => true, 'sale_price' => 0,
        ]))->assertSessionHasNoErrors();

        expect(Product::where('code', 'NEW-PRICE-1')->exists())->toBeTrue();
    });

    it('accepts a normal positive price', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 12500.5]))
            ->assertSessionHasNoErrors();

        expect((float) $this->product->fresh()->sale_price)->toBe(12500.5);
    });
});

describe('products already saved with a price of 0', function () {
    beforeEach(function () {
        $this->product->forceFill(['sale_price' => 0])->save();
    });

    it('can be renamed while the price stays at 0', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['name' => 'Renombrado', 'sale_price' => 0]))
            ->assertSessionHasNoErrors();

        expect($this->product->fresh()->name)->toBe('Renombrado');
    });

    it('can be given a real price', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 900]))
            ->assertSessionHasNoErrors();

        expect((float) $this->product->fresh()->sale_price)->toBe(900.0);
    });

    it('still rejects an empty price', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => '']))
            ->assertSessionHasErrors('sale_price');
    });

    it('does not let a priced product be zeroed', function () {
        $this->product->forceFill(['sale_price' => 500])->save();

        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 0]))
            ->assertSessionHasErrors('sale_price');
    });
});

describe('zero price follows what is actually saved as type and variable price', function () {
    beforeEach(function () {
        $this->service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'type' => 'servicio',
            'variable_price' => true, 'sale_price' => 30000, 'purchase_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true,
        ]);
    });

    it('rejects 0 when a variable service is switched to a product in the same request', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->service), priceUpdatePayload([
            'name' => $this->service->name, 'code' => $this->service->code, 'type' => 'producto', 'variable_price' => true, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');
    });

    it('rejects 0 when a variable service stops being variable in the same request', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->service), priceUpdatePayload([
            'name' => $this->service->name, 'code' => $this->service->code, 'type' => 'servicio', 'variable_price' => false, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');
    });

    it('rejects 0 on a product flagged as variable price, because only services can be', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload(['type' => 'producto', 'variable_price' => true, 'sale_price' => 0]))
            ->assertSessionHasErrors('sale_price');
    });

    it('keeps accepting 0 when the request leaves type and variable price out of a saved variable service', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->service), priceUpdatePayload([
            'name' => $this->service->name, 'code' => $this->service->code, 'sale_price' => 0,
        ]))->assertSessionHasNoErrors();
    });
});

describe('other writers of decimal(10,2) prices', function () {
    it('rejects a stock movement unit cost above the column limit', function () {
        $this->actingAs($this->admin)->post(route('stock-movements.store'), [
            'product_id' => $this->product->id, 'type' => 'ingreso', 'quantity' => 1, 'unit_cost' => 5_200_054_000,
        ])->assertSessionHasErrors('unit_cost');
    });
});

describe('prices beyond decimal(10,2)', function () {
    it('rejects a sale price above the column limit with a readable message', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 5_200_054_000]))
            ->assertSessionHasErrors(['sale_price' => 'El precio de venta no puede superar $99.999.999.']);
    });

    it('rejects a purchase price above the column limit', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['purchase_price' => 5_200_054_000]))
            ->assertSessionHasErrors(['purchase_price' => 'El precio de compra no puede superar $99.999.999.']);
    });

    it('accepts the largest price the column can hold', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload([
            'sale_price' => 99999999.99, 'purchase_price' => 99999999.99,
        ]))->assertSessionHasNoErrors();
    });

    it('rejects a supplier price above the column limit', function () {
        $supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload([
            'sync_suppliers' => true,
            'suppliers' => [['supplier_id' => $supplier->id, 'purchase_price' => 5_200_054_000]],
        ]))->assertSessionHasErrors('suppliers.0.purchase_price');
    });
});
